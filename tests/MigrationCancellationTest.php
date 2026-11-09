<?php

namespace Tests;

use App\Support\GoogleCredentials;
use App\Support\GoogleImapFolders;
use App\Support\MigrationAttempt;
use App\Support\MigrationCancellation;
use App\Support\MigrationProgress;
use App\Support\MigrationRetry;
use App\Support\SourceMailbox;
use App\Support\TestInvitation;
use App\Support\TokenRefreshFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class MigrationCancellationTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;


    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://localhost', 'migrator.start_policy' => 'manual',
            'migrator.preflight_required' => true,
            'migrator.test_destinations' => '{"destination@example.com":"mx.example.com"}',
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com', 'google-oauth.client_secret' => 'fixture']);
        Http::preventStrayRequests();
        $this->mock(GoogleImapFolders::class)->shouldReceive('discover')->andReturn([
            ['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true],
        ])->byDefault();
    }

    private function job(string $status = 'test_requested', string $kind = 'copy'): object
    {
        $invite = TestInvitation::issue('manual', true, 'Cancellation test');
        DB::table('migration_requests')->where('id', $invite['id'])->update([
            'status' => $status, 'google_connection_id' => (string) Str::uuid(),
            'expected_source_email' => 'source@example.com', 'google_authorized_email' => 'source@example.com',
            'google_token' => Crypt::encryptString('access-fixture'), 'google_token_expires_at' => now()->addHour(),
            'google_refresh_token' => Crypt::encryptString('refresh-fixture'),
            'destination_password' => Crypt::encryptString('destination-fixture'),
            'test_job_scope' => json_encode(['source' => 'source@example.com', 'destination' => 'destination@example.com',
                'destination_host' => 'mx.example.com', 'folders' => ['INBOX']]),
        ]);
        if (in_array($status, MigrationCancellation::RUNNING, true)) {
            MigrationAttempt::record((string) Str::uuid(), $invite['id'], ['max_seconds' => 3600, 'max_bytes' => 52428800, 'renewable' => true], $kind);
        }
        return DB::table('migration_requests')->where('id', $invite['id'])->first();
    }

    private function cancel(object $job): void
    {
        $this->post('/operator/requests/'.$job->id.'/cancel', [], $this->signInOperator())->assertStatus(303);
    }

    private function pause(object $job): void
    {
        $this->post('/operator/requests/'.$job->id.'/pause', [], $this->signInOperator())->assertStatus(303);
    }

    private function worker(object $job, string $action, array $extra = []): array
    {
        return ['id' => $job->id, 'action' => $action, '--attempt' => $job->active_attempt_id] + $extra;
    }

    public function test_queued_and_ready_work_is_cancelled_without_creating_a_copy_attempt(): void
    {
        foreach (MigrationCancellation::QUEUED as $status) {
            $job = $this->job($status);
            $this->cancel($job);
            $this->cancel($job); // Duplicate submissions are harmless.
            $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancelled',
                'google_token' => null, 'google_refresh_token' => null, 'destination_password' => null, 'approved_preflight_id' => null]);
            $this->assertNotNull(DB::table('migration_requests')->where('id', $job->id)->value('cancelled_at'));
            $this->assertDatabaseMissing('migration_attempts', ['request_id' => $job->id]);
            $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-queued-google', '--attempt' => (string) Str::uuid()])->assertExitCode(1);
        }
    }

    public function test_queued_copy_can_be_paused_and_resumed_for_review(): void
    {
        $job = $this->job();
        $this->guestOperator()->post('/operator/requests/'.$job->id.'/pause')->assertRedirect('/operator/login');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_requested']);
        $this->pause($job);
        $this->pause($job);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'paused']);
        $this->artisan('migrator:next-test')->assertExitCode(0);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())
            ->assertOk()->assertSee('Resume migration');
        $this->post('/operator/requests/'.$job->id.'/resume', [], $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start',
            'approved_preflight_id' => null, 'destination_password' => null]);
        $this->post('/operator/requests/'.$job->id.'/resume', [], $this->signInOperator())->assertConflict();
    }

    public function test_running_copy_pauses_only_after_confirmed_cleanup_and_fences_worker_writes(): void
    {
        $job = $this->job('test_running');
        MigrationAttempt::heartbeat($job->active_attempt_id, $job->id, 'copy');
        $this->assertTrue(MigrationProgress::report($job->id, $job->active_attempt_id, null, 4));
        $this->pause($job);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'pause_requested']);
        $this->assertDatabaseHas('migration_attempts', ['id' => $job->active_attempt_id, 'status' => 'pausing', 'messages_copied_progress' => 4]);
        foreach (['check', 'heartbeat', 'renew-token', 'succeeded', 'failed'] as $action) {
            $this->artisan('migrator:imap-test', $this->worker($job, $action))->assertExitCode(1);
        }
        $this->assertFalse(MigrationProgress::report($job->id, $job->active_attempt_id, null, 5));
        $this->post('/operator/requests/'.$job->id.'/resume', [], $this->signInOperator())->assertConflict();
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'pause-ack', '--attempt' => (string) Str::uuid()])->assertExitCode(1);
        $this->artisan('migrator:next-test')->expectsOutput('cancel_cleanup')->assertExitCode(0);
        $this->artisan('migrator:imap-test', $this->worker($job, 'pause-ack'))->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'paused',
            'google_refresh_token' => $job->google_refresh_token]);
        $this->assertDatabaseHas('migration_attempts', ['id' => $job->active_attempt_id, 'status' => 'paused', 'messages_copied_progress' => 4]);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())
            ->assertOk()->assertSee('Migration paused')->assertSee('Last reported copied count:');
    }

    public function test_pause_survives_dead_worker_and_cancellation_can_override_it(): void
    {
        $job = $this->job('test_running');
        $this->pause($job);
        $this->travel(181)->seconds();
        $this->artisan('migrator:recover-tests')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'pause_requested']);
        $this->artisan('migrator:cancel-cleanup')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'paused']);
        $this->cancel($job);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancelled', 'google_refresh_token' => null]);

        $other = $this->job('test_running');
        $this->pause($other);
        $this->cancel($other);
        $this->assertDatabaseHas('migration_requests', ['id' => $other->id, 'status' => 'cancel_requested']);
        $this->assertDatabaseHas('migration_attempts', ['id' => $other->active_attempt_id, 'status' => 'cancelling']);
        $this->artisan('migrator:imap-test', $this->worker($other, 'pause-ack'))->assertExitCode(1);
        $this->artisan('migrator:imap-test', $this->worker($other, 'cancel-ack'))->assertExitCode(0);
    }

    public function test_running_cancellation_fences_writes_and_waits_for_confirmed_host_cleanup(): void
    {
        $job = $this->job('test_running');
        MigrationAttempt::heartbeat($job->active_attempt_id, $job->id, 'preview');
        $this->assertTrue(MigrationProgress::report($job->id, $job->active_attempt_id, 10, null));
        MigrationAttempt::heartbeat($job->active_attempt_id, $job->id, 'copy');
        $this->assertTrue(MigrationProgress::report($job->id, $job->active_attempt_id, null, 4));
        $this->cancel($job);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancel_requested', 'cancelled_at' => null]);
        $this->assertDatabaseHas('migration_attempts', ['id' => $job->active_attempt_id, 'status' => 'cancelling', 'messages_copied_progress' => 4, 'finished_at' => null]);
        foreach (['check', 'heartbeat', 'renew-token', 'succeeded', 'failed'] as $action) {
            $this->artisan('migrator:imap-test', $this->worker($job, $action))->assertExitCode(1);
        }
        $this->assertFalse(MigrationProgress::report($job->id, $job->active_attempt_id, null, 5));
        $this->post('/operator/requests/'.$job->id.'/reauthorize', [], $this->signInOperator())->assertConflict();
        $this->artisan('migrator:imap-test', $this->worker($job, 'cancel-ack'))->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('migration_attempts', ['id' => $job->active_attempt_id, 'status' => 'cancelled', 'messages_copied_progress' => 4, 'copied' => null]);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Migration cancelled')
            ->assertSee('Last reported copied count:')->assertSee('Additional messages may have reached')->assertSee('Request fresh authorization');
    }

    public function test_preflight_cancellation_does_not_pin_the_source_or_create_a_copy_retry_scope(): void
    {
        $job = $this->job('preflight_running', 'preflight');
        $this->cancel($job);
        $this->artisan('migrator:imap-test', $this->worker($job, 'preflight-succeeded'))->assertExitCode(1);
        $this->artisan('migrator:imap-test', $this->worker($job, 'cancel-ack'))->assertExitCode(0);
        $this->assertNull(MigrationRetry::scope($job->id));
        $this->assertNull(SourceMailbox::retrySource($job->id));
    }

    public function test_cancellation_survives_dead_worker_and_lease_expiry_until_dispatcher_cleanup(): void
    {
        $job = $this->job('test_running');
        $this->cancel($job);
        $this->travel(181)->seconds();
        $this->artisan('migrator:recover-tests')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancel_requested']);
        $this->artisan('migrator:next-test')->expectsOutput('cancel_cleanup')->assertExitCode(0);
        $this->artisan('migrator:cancel-cleanup')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancelled']);
    }

    public function test_late_or_wrong_attempt_ack_cannot_finish_new_work_or_other_requests(): void
    {
        $first = $this->job('test_running');
        $second = $this->job('test_running');
        $this->cancel($first);
        $this->assertFalse(MigrationCancellation::confirmStopped($first->id, $second->active_attempt_id));
        $this->assertFalse(MigrationCancellation::confirmStopped($second->id, $first->active_attempt_id));
        $this->assertTrue(MigrationCancellation::confirmStopped($first->id, $first->active_attempt_id));
        $this->assertFalse(MigrationCancellation::confirmStopped($first->id, $first->active_attempt_id));
        $this->assertDatabaseHas('migration_requests', ['id' => $second->id, 'status' => 'test_running']);
    }

    public function test_completed_or_unclaimed_invitations_cannot_be_cancelled_and_auth_is_required(): void
    {
        foreach (['test_succeeded', 'awaiting_authorization', 'awaiting_start', 'test_failed'] as $status) {
            $job = $this->job($status);
            $this->post('/operator/requests/'.$job->id.'/cancel', [], $this->signInOperator())->assertConflict();
            $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => $status]);
        }
        $job = $this->job();
        $this->guestOperator()->post('/operator/requests/'.$job->id.'/cancel')->assertRedirect('/operator/login');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_requested']);
    }

    public function test_inflight_refresh_cannot_restore_credentials_after_cancellation(): void
    {
        $job = $this->job('test_running');
        DB::table('migration_requests')->where('id', $job->id)->update(['google_token_expires_at' => now()->addMinute()]);
        Http::fake(function ($request) use ($job) {
            if ($request->url() === 'https://oauth2.googleapis.com/token') {
                $this->assertTrue(MigrationCancellation::request($job->id));
                return Http::response(['access_token' => 'late-access', 'expires_in' => 3600]);
            }
            return Http::response(['email' => 'source@example.com', 'email_verified' => true]);
        });
        try {
            app(GoogleCredentials::class)->fresh($job->id, $job->active_attempt_id);
            $this->fail('Cancelled refresh was accepted.');
        } catch (TokenRefreshFailure) {
            $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'cancel_requested', 'google_token' => null, 'google_refresh_token' => null]);
        }
    }

    public function test_intentional_cancellation_does_not_enqueue_failure_email(): void
    {
        $job = $this->job('test_running');
        \App\Support\NotificationSettings::get();
        DB::table('notification_settings')->where('id', 1)->update([
            'enabled' => true, 'enabled_at' => now()->subMinute(), 'migration_failures' => true,
        ]);
        $this->cancel($job);
        app(\App\Support\EmailAlerts::class)->scan();
        $this->assertTrue(MigrationCancellation::confirmStopped($job->id, $job->active_attempt_id));
        app(\App\Support\EmailAlerts::class)->scan();
        $this->assertDatabaseCount('notification_events', 0);
    }

    private function connect(object $job, string $email): void
    {
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $response = $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $flow);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fresh-access', 'refresh_token' => 'fresh-refresh', 'expires_in' => 3600, 'scope' => 'openid email https://mail.google.com/']),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => $email, 'email_verified' => true]),
        ]);
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertStatus(303);
    }

    public function test_recovery_requires_fresh_original_mailbox_and_preflight_for_the_immutable_scope(): void
    {
        $job = $this->job('test_running');
        $this->cancel($job);
        $this->assertTrue(MigrationCancellation::confirmStopped($job->id, $job->active_attempt_id));
        $this->post('/operator/requests/'.$job->id.'/reauthorize', [], $this->signInOperator())->assertStatus(303);
        $this->connect($job, 'wrong@example.com');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_authorization', 'google_token' => null]);
        $this->connect($job, 'source@example.com');
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Resume migration')->assertDontSee('name="folders[]"', false);
        $connection = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->post('/operator/requests/'.$job->id.'/start', ['source_review_token' => SourceMailbox::reviewToken($job->id, $connection),
            'destination' => 'replacement@example.com', 'folders' => ['Wrong']], $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'preflight_requested', 'test_job_scope' => $job->test_job_scope]);
        $this->assertDatabaseHas('migration_attempts', ['id' => $job->active_attempt_id, 'status' => 'cancelled']);
    }
}
