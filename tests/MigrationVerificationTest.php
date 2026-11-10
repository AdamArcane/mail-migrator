<?php

namespace Tests;

use App\Support\GenericImapFolders;
use App\Support\MailboxConnection;
use App\Support\MigrationAttempt;
use App\Support\MigrationPreflight;
use App\Support\SourceMailbox;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MigrationVerificationTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://localhost', 'migrator.start_policy' => 'manual', 'migrator.preflight_required' => true,
            'migrator.test_destinations' => '{"destination@example.com":"imap.destination.example"}',
        ]);
    }

    public function test_verify_only_uses_original_scope_after_a_failed_preflight_and_records_the_missing_count(): void
    {
        [$id, $copy, $scope] = $this->failedCopy();
        $setup = '/operator/requests/'.$id;
        $this->get($setup, $this->signInOperator())->assertOk()->assertSee('Verify only');
        $this->post($setup.'/verify', ['destination' => 'unapproved', 'folders' => ['Different']])->assertRedirect($setup);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $id, 'status' => 'verify_requested', 'test_job_scope' => $scope, 'approved_preflight_id' => null,
        ]);
        $this->post($setup.'/verify')->assertConflict();
        $this->get($setup)->assertOk()->assertSee('Verification queued');
        $this->artisan('migrator:next-test')->expectsOutput($id)->assertSuccessful();
        $this->artisan('migrator:queued-mode', ['id' => $id])->expectsOutput('verify')->assertSuccessful();

        $attempt = (string) Str::uuid();
        $this->worker($id, $attempt, 'claim-queued-google', ['--scope-hash' => hash('sha256', $scope)])->assertExitCode(1);
        $this->worker($id, $attempt, 'claim-preflight-google', ['--scope-hash' => hash('sha256', $scope)])->assertExitCode(1);
        $this->worker($id, $attempt, 'claim-verify', ['--scope-hash' => hash('sha256', $scope)])->assertSuccessful();
        $this->assertDatabaseHas('migration_attempts', ['id' => $attempt, 'kind' => 'verify', 'scope' => $scope, 'status' => 'running']);
        $this->worker($id, $attempt, 'verify-finished', ['--missing' => '0'])->assertExitCode(1);
        $this->worker($id, $attempt, 'heartbeat', ['--phase' => 'copy'])->assertExitCode(1);
        $this->worker($id, $attempt, 'heartbeat', ['--phase' => 'verify'])->assertSuccessful();
        $this->worker($id, $attempt, 'succeeded')->assertExitCode(1);
        $this->worker($id, $attempt, 'folder-progress', ['--phase' => 'verify', '--folder-index' => '1', '--folder-slot' => '0'])->assertSuccessful();
        $this->get($setup)->assertOk()->assertSee('Checking for missing messages')->assertSee('Folder 1 of 1');
        $this->worker($id, $attempt, 'verify-finished', ['--missing' => '2'])->assertSuccessful();
        $this->worker($id, $attempt, 'verify-finished', ['--missing' => '0'])->assertExitCode(1);
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'status' => 'test_failed', 'test_failure_reason' => 'messages_missing']);
        $this->assertDatabaseHas('migration_attempts', ['id' => $copy, 'status' => 'failed', 'messages_copied_progress' => 4306]);
        $this->get($setup)->assertOk()->assertSee('2 messages are still missing')->assertSee('Verify only');

        $this->post($setup.'/verify')->assertRedirect($setup);
        $next = (string) Str::uuid();
        $this->worker($id, $next, 'claim-verify', ['--scope-hash' => hash('sha256', $scope)])->assertSuccessful();
        $this->worker($id, $next, 'heartbeat', ['--phase' => 'verify'])->assertSuccessful();
        $this->worker($id, $next, 'verify-finished', ['--missing' => '0'])->assertSuccessful();
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'status' => 'test_succeeded', 'imap_password' => null, 'test_messages_copied' => null]);
        $this->get($setup)->assertOk()->assertSee('No messages remain to copy in the original scope');
        $this->get('/operator')->assertOk()->assertSee('Verified · no messages left to copy');
    }

    public function test_incomplete_copy_and_changed_scope_are_rejected(): void
    {
        [$id, $copy, $scope] = $this->failedCopy();
        $setup = '/operator/requests/'.$id;
        DB::table('migration_attempts')->where('id', $copy)->update(['messages_copied_progress' => 4305]);
        $this->get($setup, $this->signInOperator())->assertOk()->assertDontSee('Verify only');
        $this->post($setup.'/verify')->assertConflict();

        DB::table('migration_attempts')->where('id', $copy)->update(['messages_copied_progress' => 4306]);
        $this->post($setup.'/verify')->assertRedirect($setup);
        $changed = json_encode(json_decode($scope, true) + ['date_from' => '2026-11-01'], JSON_THROW_ON_ERROR);
        DB::table('migration_requests')->where('id', $id)->update(['test_job_scope' => $changed]);
        $this->worker($id, (string) Str::uuid(), 'claim-verify', ['--scope-hash' => hash('sha256', $changed)])->assertExitCode(1);
    }

    public function test_reconnect_from_failed_preflight_keeps_original_mailboxes_and_uses_the_replacement_passwords(): void
    {
        [$id, $copy, $scope] = $this->failedCopy();
        $setup = '/operator/requests/'.$id;
        $this->get($setup, $this->signInOperator())->assertOk()
            ->assertSee('Reconnect source mailbox')->assertSee('Reconnect destination mailbox')->assertSee('Verify only');
        $sourceFlow = $this->get($setup.'/source')->assertStatus(303)->headers->get('Location');
        $destinationFlow = $this->get($setup.'/destination?reconnect=1')->assertStatus(303)->headers->get('Location');
        $this->get($sourceFlow)->assertOk()->assertSee('imap.source.example')->assertSee('source@example.com');
        $this->get($destinationFlow)->assertOk()->assertSee('imap.destination.example')->assertSee('destination@example.com');
        $imap = $this->mock(GenericImapFolders::class);
        $imap->shouldReceive('discover')->twice()->with('imap.source.example', 'source@example.com', 'replacement-source', 993, 'tls')
            ->andReturn([['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true]]);
        $imap->shouldReceive('discover')->once()->with('imap.destination.example', 'destination@example.com', 'replacement-destination', 993, 'tls')
            ->andReturn([]);
        $replacements = ['provider' => 'imap', 'host' => 'elsewhere.example.net', 'login' => 'another@example.com', 'security' => 'starttls'];
        $this->post($sourceFlow, $replacements + ['password' => 'replacement-source'])->assertRedirect($setup);
        $this->post($destinationFlow, $replacements + ['password' => 'replacement-destination'])->assertRedirect($setup);
        $job = DB::table('migration_requests')->where('id', $id)->first();
        $this->assertSame('awaiting_start', $job->status);
        $this->assertFalse((bool) $job->operator_source);
        $this->assertSame($scope, $job->test_job_scope);
        $this->assertSame($copy, $job->active_attempt_id);
        $this->assertSame('replacement-source', Crypt::decryptString($job->imap_password));
        $draft = MailboxConnection::find($job->destination_draft_id);
        $this->assertSame('destination@example.com', $draft->login);
        $this->assertSame('replacement-destination', Crypt::decryptString($draft->encrypted_password));
        $this->assertDatabaseMissing('saved_destinations', ['login' => $draft->login]);

        $this->post($setup.'/verify')->assertRedirect($setup);
        $verify = (string) Str::uuid();
        $this->worker($id, $verify, 'claim-verify', ['--scope-hash' => hash('sha256', $scope)])
            ->expectsOutput('replacement-source')->expectsOutput('replacement-destination')->assertSuccessful();
        $this->worker($id, $verify, 'failed', ['--reason' => 'verification_check_failed'])->assertSuccessful();

        $this->post($setup.'/retry')->assertRedirect($setup);
        $job = DB::table('migration_requests')->where('id', $id)->first();
        $this->post($setup.'/start', ['source_review_token' => SourceMailbox::reviewToken($id, $job)])->assertRedirect($setup);
        $queued = DB::table('migration_requests')->where('id', $id)->first();
        $this->assertSame($draft->id, $queued->destination_draft_id);
        $this->assertFalse(json_decode($queued->test_job_scope, true)['managed_destination'] ?? false);
        $check = (string) Str::uuid();
        $this->worker($id, $check, 'claim-preflight-google', ['--scope-hash' => hash('sha256', $queued->test_job_scope)])
            ->expectsOutput('replacement-source')->expectsOutput('replacement-destination')->assertSuccessful();
        $this->assertDatabaseHas('migration_attempts', [
            'id' => $check, 'destination_version' => hash_hmac('sha256', 'replacement-destination', (string) config('app.key')),
        ]);
        $this->worker($id, $check, 'heartbeat', ['--phase' => 'preview'])->assertSuccessful();
        $this->worker($id, $check, 'progress', ['--total' => '0'])->assertSuccessful();
        $this->assertTrue(MigrationPreflight::finish($id, $check, json_decode($scope, true)['resolved_folder_plan']));
        $this->post($setup.'/preflight/approve', ['preflight_id' => $check])->assertRedirect($setup);
        $this->worker($id, (string) Str::uuid(), 'claim-queued-google', ['--scope-hash' => hash('sha256', $queued->test_job_scope)])
            ->expectsOutput('replacement-source')->expectsOutput('replacement-destination')->assertSuccessful();
    }

    private function failedCopy(): array
    {
        $id = TestInvitation::issue('manual', true, 'Verify a completed copy')['id'];
        $scope = json_encode([
            'source' => 'source@example.com', 'source_provider' => 'imap', 'source_host' => 'imap.source.example',
            'source_port' => 993, 'source_security' => 'tls', 'destination' => 'destination@example.com',
            'destination_host' => 'imap.destination.example', 'folders' => ['INBOX'], 'date_through' => '2026-11-08',
            'folder_tree' => ['root' => 'Imported', 'overrides' => []],
            'resolved_folder_plan' => ['separator' => '/', 'namespace' => '', 'paths' => [
                ['source' => 'INBOX', 'target' => 'Imported/INBOX', 'exists' => true],
            ]],
        ], JSON_THROW_ON_ERROR);
        DB::table('migration_requests')->where('id', $id)->update([
            'source_provider' => 'imap', 'imap_host' => 'imap.source.example', 'imap_login' => 'source@example.com',
            'imap_security' => 'tls', 'imap_port' => 993, 'imap_password' => Crypt::encryptString('fixture-password'),
            'google_authorized_email' => 'source@example.com', 'expected_source_email' => 'source@example.com',
            'google_connection_id' => (string) Str::uuid(), 'status' => 'preflight_failed',
            'test_job_scope' => $scope, 'test_failure_reason' => 'login_failed',
        ]);
        $copy = (string) Str::uuid();
        MigrationAttempt::record($copy, $id);
        DB::table('migration_attempts')->where('id', $copy)->update([
            'status' => 'failed', 'phase' => 'rerun', 'failure_reason' => 'rerun_failed', 'finished_at' => now(),
            'messages_total' => 4306, 'messages_copied_progress' => 4306,
        ]);

        return [$id, $copy, $scope];
    }

    private function worker(string $id, string $attempt, string $action, array $options = [])
    {
        return $this->artisan('migrator:imap-test', ['id' => $id, 'action' => $action, '--attempt' => $attempt] + $options);
    }
}
