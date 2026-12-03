<?php

namespace Tests;

use App\Support\GoogleImapFolders;
use App\Support\MigrationPreflight;
use App\Support\MigrationRetry;
use App\Support\SourceMailbox;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

final class MigrationPreflightTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;


    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://localhost', 'migrator.start_policy' => 'manual',
            'migrator.preflight_required' => true,
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com', 'google-oauth.client_secret' => 'fixture',
            'migrator.worker_max_run_seconds' => 21600, 'migrator.worker_max_bytes' => 52428800]);
        Http::preventStrayRequests();
        $this->mock(GoogleImapFolders::class)->shouldReceive('discover')->andReturn([
            ['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true],
        ]);
    }

    private function job(): object
    {
        $invite = TestInvitation::issue('manual', true);
        DB::table('migration_requests')->where('id', $invite['id'])->update([
            'operator_invitation_token' => Crypt::encryptString($invite['token']),
            'status' => 'awaiting_start', 'google_connection_id' => (string) Str::uuid(),
            'expected_source_email' => 'source@example.com', 'google_authorized_email' => 'source@example.com',
            'google_token' => Crypt::encryptString('access-fixture'), 'google_token_expires_at' => now()->addHour(),
            'google_refresh_token' => Crypt::encryptString('refresh-fixture'),
        ]);
        return DB::table('migration_requests')->where('id', $invite['id'])->first();
    }

    private function queue(object $job, array $options = []): void
    {
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Run preflight');
        $this->post('/operator/requests/'.$job->id.'/start', [
            'source_review_token' => SourceMailbox::reviewToken($job->id, $job),
            'destination' => 'new', 'host' => 'mx.example.com', 'login' => 'destination@example.com',
            'password' => 'password-fixture', 'folders' => ['INBOX'],
        ] + $options, $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'preflight_requested']);
    }

    private function args(object $job, string $action, string $attempt): array
    {
        return ['id' => $job->id, 'action' => $action, '--attempt' => $attempt,
            '--scope-hash' => hash('sha256', DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope'))];
    }

    private function ready(object $job): string
    {
        $this->queue($job);
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-preflight-google', $attempt))->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'heartbeat', $attempt) + ['--phase' => 'preview'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'progress', $attempt) + ['--total' => '12'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'preflight-succeeded', $attempt))->assertExitCode(0);
        return $attempt;
    }

    #[DataProvider('autoStartPreferences')]
    public function test_successful_preflight_uses_the_latest_auto_start_preference(
        bool $initialPreference,
        ?bool $updatedPreference,
        bool $shouldQueue,
    ): void {
        $job = $this->job();
        $this->queue($job, ['auto_start_after_preflight' => (int) $initialPreference]);
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-preflight-google', $attempt))->assertExitCode(0);
        $path = '/operator/requests/'.$job->id;
        $this->get($path, $this->signInOperator())->assertOk()
            ->assertSee($initialPreference ? 'Turn off auto-start' : 'Turn on auto-start');
        if ($updatedPreference !== null) {
            $this->post($path.'/preflight/auto-start', ['auto_start_after_preflight' => (int) $updatedPreference],
                $this->signInOperator())->assertStatus(303);
        }
        $this->artisan('migrator:imap-test', $this->args($job, 'heartbeat', $attempt) + ['--phase' => 'preview'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'progress', $attempt) + ['--total' => '12'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'preflight-succeeded', $attempt))->assertExitCode(0);

        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id,
            'status' => $shouldQueue ? 'test_requested' : 'preflight_ready',
            'approved_preflight_id' => $shouldQueue ? $attempt : null,
        ]);
        $this->post($path.'/preflight/auto-start', ['auto_start_after_preflight' => (int) ! $shouldQueue],
            $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id,
            'auto_start_after_preflight' => $shouldQueue,
            'status' => $shouldQueue ? 'test_requested' : 'preflight_ready',
        ]);
    }

    public static function autoStartPreferences(): array
    {
        return [
            'enabled at setup' => [true, null, true],
            'disabled during preflight' => [true, false, false],
            'enabled during preflight' => [false, true, true],
        ];
    }

    public function test_monitoring_window_is_saved_with_the_operator_approved_setup(): void
    {
        $job = $this->job();
        $this->queue($job, ['monitoring_hours' => '48']);

        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'monitoring_hours' => 48,
            'monitoring_status' => null, 'monitoring_due_at' => null]);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())
            ->assertOk()->assertSee('New mail will be copied for 48 hours');
    }

    public function test_hosted_worker_requires_a_credit_at_claim_and_leaves_preflight_available(): void
    {
        config(['hosted.enabled' => true, 'migrator.preflight_required' => false]);
        $job = $this->job();
        $check = $this->ready($job);
        $path = '/operator/requests/'.$job->id;
        $this->get($path, $this->signInOperator())->assertOk()->assertSee('A mailbox credit is required');
        $this->post($path.'/preflight/approve', ['preflight_id' => $check], $this->signInOperator())
            ->assertSessionHasErrors('credits');

        DB::table('hosted_credit_orders')->insert([
            'id' => (string) Str::uuid(), 'credits' => 1, 'livemode' => false, 'stripe_payment_intent' => 'pi_fixture',
            'created_at' => now(), 'paid_at' => now(),
        ]);
        $this->post($path.'/preflight/approve', ['preflight_id' => $check], $this->signInOperator())->assertStatus(303);

        DB::table('hosted_payment_holds')->insert([
            'stripe_payment_intent' => 'pi_fixture', 'reason' => 'charge.refunded', 'created_at' => now(),
        ]);
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-queued-google', (string) Str::uuid()))->assertExitCode(1);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'preflight_ready']);
        $this->assertDatabaseEmpty('hosted_credit_usage');

        DB::table('hosted_payment_holds')->where('stripe_payment_intent', 'pi_fixture')->delete();
        $this->post($path.'/preflight/approve', ['preflight_id' => $check], $this->signInOperator())->assertStatus(303);
        $copy = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-queued-google', $copy))->assertSuccessful();
        $this->assertDatabaseHas('hosted_credit_usage', ['migration_id' => $job->id, 'livemode' => false]);
        $this->assertSame(0, \App\Support\HostedCredits::balance());
        $this->assertTrue(\App\Support\HostedCredits::covers($job->id));
        $this->assertFalse(\App\Support\HostedCredits::covers((string) Str::uuid()));
    }

    public function test_checks_never_queue_or_claim_a_copy_without_explicit_approval(): void
    {
        $job = $this->job();
        $attempt = $this->ready($job);
        $current = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertSame('preflight_ready', $current->status);
        $this->assertNull($current->approved_preflight_id);
        $this->assertNotNull($current->google_refresh_token);
        $this->assertSame('password-fixture', Crypt::decryptString($current->destination_password));
        $this->assertNull(MigrationRetry::scope($job->id));
        $this->assertNull(SourceMailbox::retrySource($job->id));
        $this->assertDatabaseMissing('migration_attempts', ['request_id' => $job->id, 'kind' => 'copy']);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Estimated new messages')
            ->assertSee('12')->assertSee('Start migration')->assertDontSee('password-fixture')->assertDontSee('refresh-fixture');
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-queued-google', (string) Str::uuid()))->assertExitCode(1);
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertStatus(303);
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertConflict();
        $copy = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-queued-google', $copy))->assertExitCode(0);
        $this->assertDatabaseHas('migration_attempts', ['id' => $copy, 'kind' => 'copy']);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_running', 'destination_password' => null]);
    }

    public function test_requeued_preflight_shows_waiting_without_progress_from_previous_check(): void
    {
        $job = $this->job();
        $attempt = $this->ready($job);
        $setup = '/operator/requests/'.$job->id;
        $this->post($setup.'/preflight/reset', [], $this->signInOperator())->assertStatus(303);
        $this->queue($job);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'active_attempt_id' => $attempt]);

        $page = $this->get($setup, $this->signInOperator())->assertOk()->assertSee('Waiting for a worker')
            ->assertSee('Leave queue and edit setup')->assertDontSee('Review setup and repeat preflight');
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertCount(0, $xpath->query('//ol[@aria-label="Preflight steps"]/li[@aria-current or @class="is-complete"]'));
    }

    public function test_folder_editor_requires_a_resolved_plan_and_pins_it_to_the_copy_scope(): void
    {
        config(['migrator.preflight_required' => false]);
        $job = $this->job();
        $this->queue($job, ['destination_root' => 'Imported', 'folder_overrides' => '[]']);
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-preflight-google', $attempt))->assertSuccessful();
        $folder = $this->args($job, 'preflight-folder', $attempt) + ['--folder-index' => '1', '--folder-slot' => '0'];
        $this->artisan('migrator:imap-test', $folder)->assertExitCode(1);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Checking mailbox connections');
        $this->artisan('migrator:imap-test', $this->args($job, 'heartbeat', $attempt) + ['--phase' => 'preview'])->assertSuccessful();
        $this->artisan('migrator:imap-test', array_replace($folder, ['--folder-slot' => '1']))->assertExitCode(1);
        $this->artisan('migrator:imap-test', $folder)->assertSuccessful();
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()
            ->assertSee('Analyzing selected folders')->assertSee('Folder 1 of 1')->assertDontSee('Start migration');
        $this->artisan('migrator:imap-test', $this->args($job, 'progress', $attempt) + ['--total' => '12'])->assertSuccessful();
        $this->artisan('migrator:imap-test', $this->args($job, 'preflight-succeeded', $attempt))->assertExitCode(1);
        $plan = ['separator' => '.', 'namespace' => 'INBOX.', 'paths' => [
            ['source' => 'INBOX', 'target' => 'INBOX.Imported.INBOX', 'exists' => false],
        ]];
        $this->assertTrue(MigrationPreflight::finish($job->id, $attempt, $plan));
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()
            ->assertSee('Resolved destination folders')->assertSee('INBOX.Imported.INBOX')->assertSee('To be created');
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertStatus(303);
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-queued-google', (string) Str::uuid()))->assertSuccessful();
        $this->assertSame($plan, MigrationRetry::scope($job->id)['resolved_folder_plan']);
    }

    public function test_preflight_worker_cannot_enter_copy_phase_or_report_normal_copy_success(): void
    {
        $job = $this->job();
        $this->queue($job);
        $attempt = (string) Str::uuid();
        $args = $this->args($job, 'claim-preflight-google', $attempt);
        $this->artisan('migrator:imap-test', $args)->assertExitCode(0);
        $this->artisan('migrator:imap-test', $args)->assertExitCode(1);
        foreach (['copy', 'rerun'] as $phase) {
            $this->artisan('migrator:imap-test', $this->args($job, 'heartbeat', $attempt) + ['--phase' => $phase])->assertExitCode(1);
        }
        $this->artisan('migrator:imap-test', $this->args($job, 'succeeded', $attempt))->assertExitCode(1);
        $this->artisan('migrator:imap-test', $this->args($job, 'preflight-succeeded', $attempt))->assertExitCode(1);
        $this->artisan('migrator:imap-test', $this->args($job, 'progress', $attempt) + ['--copied' => '1'])->assertExitCode(1);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'preflight_running']);
    }

    public function test_reconnect_scope_credentials_and_limits_changes_invalidate_result(): void
    {
        foreach (['connection', 'scope', 'credential', 'saved_credential', 'limits', 'expiry', 'revoked'] as $change) {
            config(['migrator.worker_max_bytes' => 52428800]);
            $job = $this->job();
            $attempt = $this->ready($job);
            match ($change) {
                'connection' => DB::table('migration_requests')->where('id', $job->id)->update(['google_connection_id' => (string) Str::uuid()]),
                'scope' => DB::table('migration_requests')->where('id', $job->id)->update(['test_job_scope' => str_replace('INBOX', 'Other', DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope'))]),
                'credential' => DB::table('migration_requests')->where('id', $job->id)->update(['destination_password' => Crypt::encryptString('changed')]),
                'saved_credential' => DB::table('saved_destinations')->insert(['host' => 'mx.example.com', 'login' => 'destination@example.com', 'encrypted_password' => Crypt::encryptString('changed')]),
                'limits' => config(['migrator.worker_max_bytes' => 104857600]),
                'expiry' => DB::table('migration_attempts')->where('id', $attempt)->update(['valid_until' => now()]),
                'revoked' => DB::table('migration_requests')->where('id', $job->id)->update(['expires_at' => now()]),
            };
            $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertConflict();
        }
    }

    public function test_access_token_rotation_preserves_result_but_expiry_before_claim_requires_new_checks(): void
    {
        $job = $this->job();
        $attempt = $this->ready($job);
        DB::table('migration_requests')->where('id', $job->id)->update(['google_token' => Crypt::encryptString('rotated-access')]);
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertStatus(303);
        $this->travel(MigrationPreflight::VALID_SECONDS + 1)->seconds();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-queued-google', (string) Str::uuid()))->assertExitCode(1);
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start', 'destination_password' => null]);
    }

    public function test_interruption_recovery_fences_late_results_and_preserves_copy_retry_rules(): void
    {
        $job = $this->job();
        $this->queue($job);
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-preflight-google', $attempt))->assertExitCode(0);
        $this->travel(181)->seconds();
        $this->artisan('migrator:recover-tests')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'preflight_failed', 'destination_password' => null]);
        $this->artisan('migrator:imap-test', $this->args($job, 'preflight-succeeded', $attempt))->assertExitCode(1);
        $this->assertNull(SourceMailbox::retrySource($job->id));
        $this->assertNull(MigrationRetry::scope($job->id));
    }

    public function test_approval_cannot_cross_requests_or_skip_operator_authentication(): void
    {
        $first = $this->job();
        $attempt = $this->ready($first);
        $second = $this->job();
        $this->guestOperator()->post('/operator/requests/'.$first->id.'/preflight/approve', ['preflight_id' => $attempt])->assertRedirect('/operator/login');
        $this->post('/operator/requests/'.$second->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertConflict();
        $this->post('/operator/requests/'.$first->id.'/preflight/reset', [], $this->signInOperator())->assertStatus(303);
        $this->post('/operator/requests/'.$first->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertConflict();
    }

    public function test_failed_preflight_clears_attempt_credentials_preserves_grant_and_cannot_be_approved(): void
    {
        $job = $this->job();
        $this->queue($job);
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-preflight-google', $attempt))->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'failed', $attempt) + ['--reason' => 'login_failed'])->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'preflight_failed',
            'destination_password' => null, 'google_token' => null]);
        $this->assertNotNull(DB::table('migration_requests')->where('id', $job->id)->value('google_refresh_token'));
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertConflict();
    }

    public function test_expired_unapproved_checks_clear_the_retained_one_time_credential(): void
    {
        $job = $this->job();
        $this->ready($job);
        $this->travel(MigrationPreflight::VALID_SECONDS + 1)->seconds();
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start', 'destination_password' => null]);
    }

    public function test_zero_message_preview_is_valid_and_token_renewal_during_checks_preserves_binding(): void
    {
        $job = $this->job();
        $this->queue($job);
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $this->args($job, 'claim-preflight-google', $attempt))->assertExitCode(0);
        DB::table('migration_requests')->where('id', $job->id)->update(['google_token_expires_at' => now()->addMinute()]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'renewed-fixture', 'expires_in' => 3600]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => 'source@example.com', 'email_verified' => true]),
        ]);
        $this->artisan('migrator:imap-test', $this->args($job, 'renew-token', $attempt))->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'heartbeat', $attempt) + ['--phase' => 'preview'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'progress', $attempt) + ['--total' => '0'])->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->args($job, 'preflight-succeeded', $attempt))->assertExitCode(0);
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertStatus(303);
    }

    public function test_recipient_sees_checks_without_counts_and_reconnect_invalidates_result(): void
    {
        $job = $this->job();
        $attempt = $this->ready($job);
        $token = Crypt::decryptString($job->operator_invitation_token);
        $this->get('/invite/'.$token)->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('Waiting for operator review')->assertDontSee('Estimated new messages:');
        $this->get('/embed/'.$token)->assertOk()->assertSee('Waiting for operator review')->assertDontSee('Estimated new messages:');
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertStatus(303);
        $this->post('/operator/requests/'.$job->id.'/preflight/approve', ['preflight_id' => $attempt], $this->signInOperator())->assertConflict();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_authorization', 'destination_password' => null]);
    }
}
