<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class ClientMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_job_requires_mock_consent_and_operator_start(): void
    {
        $job = $this->invite('manual');
        $status = '/migration/'.$job->id;

        $this->get($status)->assertNotFound();
        $this->post($status.'/mock/google')->assertNotFound();
        $this->get('/invite/'.str_repeat('b', 64))->assertNotFound();
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);

        $this->get($job->link)->assertStatus(303)->assertHeader('Location', $status);
        $this->get($status)->assertOk()->assertSee('target="_blank"', false);
        $this->get($status.'/mock/google')->assertOk()->assertSee('Simulate Google authorization');
        $this->get($status.'/mock/unknown')->assertNotFound();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_authorization']);

        $this->post($status.'/mock/google')->assertStatus(303);
        $this->get($status)->assertOk()->assertSee('Waiting for operator approval');
        $this->post($status.'/mock/microsoft')->assertConflict();
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id,
            'status' => 'awaiting_start',
            'mock_provider' => 'google',
            'queued_at' => null,
        ]);
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(0);
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
        $this->get($status)->assertOk()->assertSee('Queued in test mode');
        $this->assertNotNull(DB::table('migration_requests')->where('id', $job->id)->value('queued_at'));
    }

    public function test_automatic_policy_is_saved_per_request_and_queues_once(): void
    {
        $job = $this->invite('automatic');
        $status = '/migration/'.$job->id;
        config(['migrator.start_policy' => 'manual']);

        $this->get($job->link)->assertStatus(303);
        $this->post($status.'/mock/microsoft')->assertStatus(303);
        $this->post($status.'/mock/microsoft')->assertConflict();
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id,
            'start_policy' => 'automatic',
            'status' => 'queued',
            'mock_provider' => 'microsoft',
        ]);
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
    }

    public function test_revoked_invitation_blocks_existing_session_and_operator_start(): void
    {
        $job = $this->invite('manual');
        $status = '/migration/'.$job->id;

        $this->get($job->link)->assertStatus(303);
        $this->post($status.'/mock/google')->assertStatus(303);
        $this->artisan('migrator:revoke', ['id' => $job->id])->assertExitCode(0);
        $this->get($job->link)->assertNotFound();
        $this->get($status)->assertNotFound();
        $this->post($status.'/mock/google')->assertNotFound();
        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
    }

    public function test_expired_invitation_and_other_requests_are_inaccessible(): void
    {
        $first = $this->invite('manual');
        $second = $this->invite('automatic');

        $this->get($first->link)->assertStatus(303);
        $this->get('/migration/'.$second->id)->assertNotFound();
        $this->travel(8)->days();
        $this->get($first->link)->assertNotFound();
        $this->get('/migration/'.$first->id)->assertNotFound();
    }

    public function test_invalid_policy_does_not_issue_an_invitation(): void
    {
        config(['migrator.start_policy' => 'unexpected']);

        $this->artisan('migrator:invite')->assertExitCode(1);
        $this->assertDatabaseCount('migration_requests', 0);
    }

    public function test_manual_worker_claim_is_exclusive_and_status_is_visible(): void
    {
        $job = $this->invite('manual');
        $status = '/migration/'.$job->id;
        $transition = fn (string $action) => $this->artisan('migrator:imap-test', [
            'id' => $job->id,
            'action' => $action,
        ]);

        $transition('claim')->assertExitCode(1);
        $this->get($job->link)->assertStatus(303);
        $this->post($status.'/mock/google')->assertStatus(303);
        $transition('claim')->assertExitCode(0);
        $transition('claim')->assertExitCode(1);
        $this->get($status)->assertOk()->assertSee('Test copy running');
        $transition('succeeded')->assertExitCode(0);
        $transition('failed')->assertExitCode(1);
        $this->get($status)->assertOk()->assertSee('Test copy complete');
    }

    public function test_worker_refuses_automatic_requests_and_reports_failure(): void
    {
        $auto = $this->invite('automatic');
        $this->get($auto->link)->assertStatus(303);
        $this->post('/migration/'.$auto->id.'/mock/google')->assertStatus(303);
        $this->artisan('migrator:imap-test', ['id' => $auto->id, 'action' => 'claim'])->assertExitCode(1);

        $manual = $this->invite('manual');
        $this->get($manual->link)->assertStatus(303);
        $status = '/migration/'.$manual->id;
        $this->post($status.'/mock/google')->assertStatus(303);
        $this->artisan('migrator:imap-test', ['id' => $manual->id, 'action' => 'claim'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', ['id' => $manual->id, 'action' => 'failed'])->assertExitCode(0);
        $this->get($status)->assertOk()->assertSee('Test copy could not be verified');
    }

    private function invite(string $policy): object
    {
        config(['migrator.start_policy' => $policy]);
        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('migrator:invite'));
        $output = trim(\Illuminate\Support\Facades\Artisan::output());
        [$idLine, $url] = explode("\n", $output);
        $id = substr($idLine, strlen('Request: '));
        $link = parse_url($url, PHP_URL_PATH);
        $token = basename($link);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'invitation_hash' => hash('sha256', $token)]);
        $this->mockConsoleOutput = true;

        return (object) ['id' => $id, 'link' => $link];
    }
}
