<?php

namespace Tests;

use App\Support\MigrationAttempt;
use App\Support\MigrationProgress;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class MigrationProgressTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private function running(): array
    {
        $invite = TestInvitation::issue('manual', true);
        DB::table('migration_requests')->where('id', $invite['id'])->update([
            'status' => 'test_running', 'google_connection_id' => (string) Str::uuid(),
            'google_authorized_email' => 'source@example.com', 'expected_source_email' => 'source@example.com',
        ]);
        $attempt = (string) Str::uuid();
        MigrationAttempt::record($attempt, $invite['id'], ['max_seconds' => 3600, 'max_bytes' => 52428800, 'renewable' => true]);
        return $invite + ['attempt' => $attempt];
    }

    public function test_preview_total_and_copy_counts_are_fenced_monotonic_and_phase_specific(): void
    {
        $job = $this->running();
        $id = $job['id'];
        $attempt = $job['attempt'];
        $this->assertFalse(MigrationProgress::report($id, $attempt, 10, null));
        MigrationAttempt::heartbeat($attempt, $id, 'preview');
        $this->assertTrue(MigrationProgress::report($id, $attempt, 10, null));
        $this->assertFalse(MigrationProgress::report($id, $attempt, 11, null));
        $this->assertFalse(MigrationProgress::report($id, $attempt, null, 1));
        MigrationAttempt::heartbeat($attempt, $id, 'copy');
        $this->assertTrue(MigrationProgress::report($id, $attempt, null, 7));
        $this->assertFalse(MigrationProgress::report($id, $attempt, null, 6));
        $this->assertFalse(MigrationProgress::report($id, $attempt, null, -1));
        $this->assertFalse(MigrationProgress::report($id, (string) Str::uuid(), null, 9));
        $this->assertFalse(MigrationProgress::report($id, $attempt, 10, 7));
        $this->assertSame(7, MigrationProgress::forRequest($id)->messages_copied_progress);
        $this->travel(181)->seconds();
        $this->assertFalse(MigrationProgress::report($id, $attempt, null, 9));
    }

    public function test_cli_rejects_invalid_counts_and_accepts_current_attempt(): void
    {
        $job = $this->running();
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'preview');
        $args = ['id' => $job['id'], 'action' => 'progress', '--attempt' => $job['attempt']];
        $this->artisan('migrator:imap-test', $args + ['--total' => '123'])->assertExitCode(0);
        foreach (['-1', '1e3', '1.5', '1000000000'] as $invalid) {
            $this->artisan('migrator:imap-test', $args + ['--total' => $invalid])->assertExitCode(1);
        }
        $this->artisan('migrator:imap-test', $args)->assertExitCode(1);
    }

    public function test_client_and_embed_display_live_progress_without_exposing_other_requests(): void
    {
        $job = $this->running();
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'preview');
        MigrationProgress::report($job['id'], $job['attempt'], 100, null);
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'copy');
        MigrationProgress::report($job['id'], $job['attempt'], null, 37);
        $this->get('/migration/'.$job['id'])->assertNotFound();
        $this->get('/invite/'.$job['token'])->assertStatus(303);
        $this->get('/migration/'.$job['id'])->assertOk()->assertSee('Migration in progress')->assertDontSee('37 messages copied')->assertDontSee('planned copy')->assertSee('data-poll="true"', false)->assertDontSee('@if')->assertDontSee('@endif');
        $this->get('/embed/'.$job['token'])->assertOk()->assertDontSee('37 messages copied')->assertSee('migration-progress.js')->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors https://portal.arcanetechct.com");
        $this->get('/operator/requests/'.$job['id'], $this->signInOperator())->assertOk()->assertSee('37 messages copied');
        $other = TestInvitation::issue('manual', true);
        $this->get('/migration/'.$other['id'])->assertNotFound();
    }

    public function test_zero_total_verification_and_completion_are_distinct(): void
    {
        $job = $this->running();
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'preview');
        MigrationProgress::report($job['id'], $job['attempt'], 0, null);
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'rerun');
        $this->get('/invite/'.$job['token']);
        $this->get('/migration/'.$job['id'])->assertOk()->assertSee('Migration in progress')->assertDontSee('Migration complete');
        DB::table('migration_requests')->where('id', $job['id'])->update(['status' => 'test_succeeded']);
        DB::table('migration_attempts')->where('id', $job['attempt'])->update(['status' => 'succeeded', 'copied' => 0]);
        $this->get('/migration/'.$job['id'])->assertOk()->assertSee('Migration complete')->assertSee('data-poll="false"', false);
    }

    public function test_operator_progress_tracks_copy_and_verification_folders_separately(): void
    {
        $job = $this->running();
        $id = $job['id'];
        $attempt = $job['attempt'];
        DB::table('migration_attempts')->where('id', $attempt)->update([
            'scope' => json_encode([
                'destination' => 'target@example.com', 'destination_host' => 'imap.example.com',
                'folders' => ['INBOX', 'Private Archive'],
            ], JSON_THROW_ON_ERROR),
        ]);
        $args = ['id' => $id, 'action' => 'folder-progress', '--attempt' => $attempt];
        $operator = $this->signInOperator();
        $url = '/operator/requests/'.$id;

        MigrationAttempt::heartbeat($attempt, $id, 'copy');
        $this->artisan('migrator:imap-test', $args + ['--phase' => 'copy', '--folder-index' => '2', '--folder-slot' => '1'])->assertExitCode(0);
        $this->assertFalse(MigrationProgress::reportFolder($id, $attempt, 'copy', 1, 0));
        $this->assertFalse(MigrationProgress::reportFolder($id, $attempt, 'copy', 2, 2));
        MigrationAttempt::heartbeat($attempt, $id, 'copy');
        MigrationProgress::report($id, $attempt, null, 37);
        $this->get($url, $operator)->assertOk()->assertSee('Copying Private Archive')->assertSee('Folder 2 of 2')->assertSee('37 messages copied');
        $this->get('/invite/'.$job['token'])->assertStatus(303);
        $this->get('/migration/'.$id)->assertOk()->assertDontSee('Private Archive');
        $this->get('/embed/'.$job['token'])->assertOk()->assertDontSee('Private Archive');

        MigrationAttempt::heartbeat($attempt, $id, 'rerun');
        $this->assertNull(MigrationProgress::forRequest($id)->current_folder_index);
        $this->assertFalse(MigrationProgress::reportFolder($id, $attempt, 'copy', 2, 1));
        $this->get($url, $operator)->assertOk()->assertSee('Verifying copied messages')->assertDontSee('Verifying Private Archive');
        $this->assertTrue(MigrationProgress::reportFolder($id, $attempt, 'rerun', 1, 0));
        $this->get($url, $operator)->assertOk()->assertSee('Verifying INBOX')->assertSee('Folder 1 of 2')->assertSee('37 messages copied');
    }

    public function test_transfer_limit_reason_is_visible_to_client_and_operator(): void
    {
        $job = $this->running();
        $this->artisan('migrator:imap-test', [
            'id' => $job['id'], 'action' => 'failed', '--attempt' => $job['attempt'], '--reason' => 'transfer_limit',
        ])->assertExitCode(0);
        $this->get('/invite/'.$job['token']);
        $this->get('/migration/'.$job['id'])->assertOk()->assertSee('Migration needs review')->assertDontSee('configured transfer-size limit');
        $this->get('/embed/'.$job['token'])->assertOk()->assertSee('Migration needs review')->assertDontSee('configured transfer-size limit');
        $this->get('/operator/requests/'.$job['id'], $this->signInOperator())
            ->assertOk()->assertSee('configured transfer-size limit');
    }

    public function test_worker_records_classified_transfer_exit_and_logs_only_validated_diagnostics(): void
    {
        $job = $this->running();
        $args = [
            'id' => $job['id'], 'action' => 'failed', '--attempt' => $job['attempt'], '--reason' => 'copy_failed',
        ];
        $logger = Log::spy();
        $logger->shouldReceive('channel')->once()->with('daily')->andReturnSelf();
        $logger->shouldReceive('warning')->once()->with('IMAP transfer process exited unsuccessfully.', [
            'attempt' => $job['attempt'], 'phase' => 'copy', 'exit_code' => 113, 'reason' => 'destination_quota',
        ]);

        $this->artisan('migrator:imap-test', $args + ['--phase' => 'copy', '--transfer-exit' => '256'])->assertExitCode(1);
        $this->artisan('migrator:imap-test', $args + ['--phase' => 'invalid', '--transfer-exit' => '113'])->assertExitCode(1);
        $this->artisan('migrator:imap-test', $args + ['--phase' => 'copy', '--transfer-exit' => '113'])->assertSuccessful();
        $this->assertDatabaseHas('migration_attempts', ['id' => $job['attempt'], 'failure_reason' => 'destination_quota']);
        $this->get('/operator/requests/'.$job['id'], $this->signInOperator())
            ->assertOk()->assertSee('destination mailbox reported that its storage quota was exceeded');
    }

    public function test_reauthorization_and_requeue_hide_old_progress_but_preserve_history(): void
    {
        $job = $this->running();
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'preview');
        MigrationProgress::report($job['id'], $job['attempt'], 587, null);
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'copy');
        MigrationProgress::report($job['id'], $job['attempt'], null, 171);
        DB::table('migration_attempts')->where('id', $job['attempt'])->update(['status' => 'failed']);
        $this->get('/invite/'.$job['token']);
        foreach (['awaiting_authorization', 'awaiting_start', 'test_requested'] as $state) {
            DB::table('migration_requests')->where('id', $job['id'])->update(['status' => $state]);
            $this->assertNull(MigrationProgress::forRequest($job['id']));
            $this->get('/migration/'.$job['id'])->assertOk()->assertDontSee('171 messages copied')->assertDontSee('Copying messages');
            $this->get('/embed/'.$job['token'])->assertOk()->assertDontSee('171 messages copied')->assertDontSee('Copying messages');
            $this->get('/operator/requests/'.$job['id'], $this->signInOperator())
                ->assertOk()->assertDontSee('171 messages copied')->assertSee('Attempt history');
        }
        $this->assertDatabaseHas('migration_attempts', ['id' => $job['attempt'], 'messages_total' => 587, 'messages_copied_progress' => 171]);
    }

    public function test_retry_never_inherits_previous_attempt_counts_and_new_mail_cannot_overflow_bar(): void
    {
        $job = $this->running();
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'preview');
        MigrationProgress::report($job['id'], $job['attempt'], 1, null);
        MigrationAttempt::heartbeat($job['attempt'], $job['id'], 'copy');
        MigrationProgress::report($job['id'], $job['attempt'], null, 2);
        $this->get('/invite/'.$job['token']);
        $this->get('/migration/'.$job['id'])->assertOk()->assertSee('Migration in progress')->assertDontSee('2 messages copied');
        $newAttempt = (string) Str::uuid();
        MigrationAttempt::record($newAttempt, $job['id'], ['max_seconds' => 3600, 'max_bytes' => 1, 'renewable' => true]);
        $this->assertNull(MigrationProgress::forRequest($job['id'])->messages_total);
        $this->assertFalse(MigrationProgress::report($job['id'], $job['attempt'], null, 3));
        $this->get('/migration/'.$job['id'])->assertOk()->assertDontSee('2 messages copied')->assertSee('Migration in progress');
    }
}
