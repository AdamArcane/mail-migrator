<?php

namespace Tests;

use App\Support\GoogleCredentials;
use App\Support\MigrationAttempt;
use App\Support\SourceMailbox;
use App\Support\TestInvitation;
use App\Support\TokenRefreshFailure;
use App\Support\WorkerLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class GoogleCredentialsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function connection(): object
    {
        $id = TestInvitation::issue('manual', true)['id'];
        DB::table('migration_requests')->where('id', $id)->update([
            'status' => 'awaiting_start', 'expected_source_email' => 'source@example.com',
            'google_authorized_email' => 'source@example.com', 'google_connection_id' => (string) Str::uuid(),
            'google_token' => Crypt::encryptString('expired-access'), 'google_token_expires_at' => now()->subMinute(),
            'google_refresh_token' => Crypt::encryptString('private-refresh'),
        ]);
        return DB::table('migration_requests')->where('id', $id)->first();
    }

    private function provider(array $token = [], string $email = 'source@example.com'): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response($token + ['access_token' => 'new-access', 'expires_in' => 3600]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => $email, 'email_verified' => true]),
        ]);
    }

    private function fails(object $job, bool $permanent): void
    {
        try {
            app(GoogleCredentials::class)->fresh($job->id);
            $this->fail('Refresh should fail.');
        } catch (TokenRefreshFailure $error) {
            $this->assertSame($permanent, $error->permanent);
            $this->assertStringNotContainsString('private-refresh', $error->getMessage());
        }
    }

    public function test_refresh_rotates_encrypted_secrets_without_invalidating_operator_review(): void
    {
        $job = $this->connection();
        $review = SourceMailbox::reviewToken($job->id, $job);
        $this->provider(['refresh_token' => 'rotated-refresh', 'refresh_token_expires_in' => 7200]);
        $fresh = app(GoogleCredentials::class)->fresh($job->id);
        $this->assertSame('new-access', Crypt::decryptString($fresh->google_token));
        $this->assertSame('rotated-refresh', Crypt::decryptString($fresh->google_refresh_token));
        $this->assertNotSame('rotated-refresh', $fresh->google_refresh_token);
        $this->assertNotNull($fresh->google_refresh_token_expires_at);
        $this->assertNull($fresh->google_refresh_claim);
        $this->assertSame($review, SourceMailbox::reviewToken($fresh->id, $fresh));
        Http::assertSent(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'private-refresh');
        app(GoogleCredentials::class)->fresh($job->id);
        Http::assertSentCount(2);
    }

    public function test_revoked_grant_clears_credentials_and_queue_approval(): void
    {
        $job = $this->connection();
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_requested', 'queued_at' => now(), 'destination_password' => Crypt::encryptString('destination')]);
        Http::fake(['*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'private-refresh'], 400)]);
        $this->fails($job, true);
        $fresh = DB::table('migration_requests')->where('id', $job->id)->first();
        foreach (GoogleCredentials::clear() as $key => $_) {
            $this->assertNull($fresh->$key);
        }
        $this->assertSame('awaiting_start', $fresh->status);
        $this->assertNull($fresh->destination_password);
        $this->assertNull($fresh->queued_at);
    }

    public function test_temporary_outage_releases_claim_and_preserves_refresh_token(): void
    {
        $job = $this->connection();
        Http::fake(['*' => Http::response([], 503)]);
        $this->fails($job, false);
        $fresh = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertSame($job->google_refresh_token, $fresh->google_refresh_token);
        $this->assertNull($fresh->google_refresh_claim);
    }

    public function test_different_identity_cannot_replace_connected_mailbox(): void
    {
        $job = $this->connection();
        $this->provider([], 'other@example.com');
        $this->fails($job, true);
        $fresh = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertSame('source@example.com', $fresh->google_authorized_email);
        $this->assertNull($fresh->google_refresh_token);
    }

    public function test_missing_mail_scope_in_refresh_response_invalidates_grant(): void
    {
        $job = $this->connection();
        $this->provider(['scope' => 'openid email']);
        $this->fails($job, true);
        Http::assertSentCount(1);
    }

    public function test_in_flight_refresh_claim_prevents_parallel_provider_requests(): void
    {
        $job = $this->connection();
        DB::table('migration_requests')->where('id', $job->id)->update(['google_refresh_claim' => (string) Str::uuid(), 'google_refresh_claim_expires_at' => now()->addMinute()]);
        $this->fails($job, false);
        Http::assertNothingSent();
    }

    public function test_response_from_previous_connection_cannot_overwrite_reconnection(): void
    {
        $job = $this->connection();
        $newConnection = (string) Str::uuid();
        Http::fake(function ($request) use ($job, $newConnection) {
            DB::table('migration_requests')->where('id', $job->id)->update([
                'google_connection_id' => $newConnection, 'google_refresh_claim' => null,
                'google_token' => Crypt::encryptString('replacement-access'),
            ]);
            return Http::response(str_contains($request->url(), '/token')
                ? ['access_token' => 'late-access', 'expires_in' => 3600]
                : ['email' => 'source@example.com', 'email_verified' => true]);
        });
        $this->fails($job, true);
        $fresh = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertSame($newConnection, $fresh->google_connection_id);
        $this->assertSame('replacement-access', Crypt::decryptString($fresh->google_token));
    }

    public function test_late_refresh_response_cannot_commit_after_refresh_lease_expires(): void
    {
        $job = $this->connection();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/userinfo')) {
                $this->travel(61)->seconds();
                return Http::response(['email' => 'source@example.com', 'email_verified' => true]);
            }
            return Http::response(['access_token' => 'late-access', 'expires_in' => 3600]);
        });
        $this->fails($job, true);
        $this->assertNull(DB::table('migration_requests')->where('id', $job->id)->value('google_token'));
    }

    public function test_attempt_lease_extends_but_never_past_hard_limit_or_after_expiry(): void
    {
        $job = $this->connection();
        $attempt = (string) Str::uuid();
        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_running']);
        MigrationAttempt::record($attempt, $job->id, ['max_seconds' => 400, 'max_bytes' => 1234, 'renewable' => true]);
        $this->travel(150)->seconds();
        $this->assertTrue(MigrationAttempt::heartbeat($attempt, $job->id, 'copy'));
        $this->travel(150)->seconds();
        $this->assertTrue(MigrationAttempt::heartbeat($attempt, $job->id, 'rerun'));
        $record = DB::table('migration_attempts')->where('id', $attempt)->first();
        $this->assertSame($record->hard_deadline_at, $record->deadline_at);
        $this->assertSame('rerun', $record->phase);
        $this->travel(101)->seconds();
        $this->assertFalse(MigrationAttempt::heartbeat($attempt, $job->id, 'copy'));
        $this->assertSame(1, MigrationAttempt::recover());
        $this->assertSame($job->google_refresh_token, DB::table('migration_requests')->where('id', $job->id)->value('google_refresh_token'));
    }

    public function test_renewal_requires_current_attempt_and_completion_deletes_refresh_token(): void
    {
        $job = $this->connection();
        $attempt = (string) Str::uuid();
        $this->provider();
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-google', '--attempt' => $attempt])->assertExitCode(0);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'renew-token', '--attempt' => (string) Str::uuid()])->assertExitCode(1);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'metadata', '--attempt' => $attempt])->expectsOutputToContain('"renewable":true')->assertExitCode(0);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'succeeded', '--attempt' => $attempt, '--copied' => '0', '--skipped' => '0', '--rerun-copied' => '0'])->assertExitCode(0);
        $this->assertNull(DB::table('migration_requests')->where('id', $job->id)->value('google_refresh_token'));
        Http::assertSentCount(2);
    }

    public function test_legacy_access_only_runs_remain_bounded_and_expired_requests_lose_credentials(): void
    {
        $job = $this->connection();
        $this->assertSame(21600, WorkerLimits::forRequest($job)['max_seconds']);
        $job->google_refresh_token = null;
        $job->google_token_expires_at = now()->addMinutes(7)->toDateTimeString();
        $limits = WorkerLimits::forRequest($job);
        $this->assertLessThanOrEqual(360, $limits['max_seconds']);
        $this->assertFalse($limits['renewable']);
        $this->assertSame(52428800, $limits['max_bytes']);
        DB::table('migration_requests')->where('id', $job->id)->update(['expires_at' => now()->subSecond()]);
        GoogleCredentials::purgeExpired();
        $this->assertNull(DB::table('migration_requests')->where('id', $job->id)->value('google_refresh_token'));
    }
}
