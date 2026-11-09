<?php

namespace Tests;

use App\Http\GoogleConsentController;
use App\Support\GoogleImapFolders;
use App\Support\SourceMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class SourceMailboxTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private const FIRST = 'first@example.com';
    private const SECOND = 'second@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://localhost', 'migrator.start_policy' => 'manual',

            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com',
            'google-oauth.client_secret' => 'fixture-secret',
            'google-oauth.test_email' => self::FIRST,
            'migrator.test_google_sources' => self::FIRST,
            'migrator.test_destinations' => '{"destination@example.com":"mx.example.com"}',
        ]);
        Http::preventStrayRequests();
        $this->mock(GoogleImapFolders::class)->shouldReceive('discover')->andReturn([
            ['name' => 'Selected folder', 'delimiter' => '/', 'selectable' => true],
        ])->byDefault();
    }

    private function invitation(): object
    {
        $response = $this->post('/operator/invites', ['name' => 'Mailbox migration'], $this->signInOperator())->assertStatus(303);
        $id = explode('/', $response->headers->get('Location'))[3];
        return DB::table('migration_requests')->where('id', $id)->first();
    }

    private function startConsent(object $job): array
    {
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('Source provider');
        $response = $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertContains('select_account', explode(' ', $query['prompt']));
        $this->assertContains('consent', explode(' ', $query['prompt']));
        $this->assertArrayNotHasKey('login_hint', $query);
        $this->assertSessionMissingAccountHint();
        return $query;
    }

    private function assertSessionMissingAccountHint(): void
    {
        $this->assertArrayNotHasKey('email', session('google_flow'));
    }

    private function fakeGoogle(string $identity, string $token = 'fixture-token', bool $verified = true, string $scope = 'openid email https://mail.google.com/'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => $token, 'expires_in' => 3600, 'scope' => $scope]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => $identity, 'email_verified' => $verified]),
        ]);
    }

    private function connect(object $job, string $email, string $token = 'fixture-token'): void
    {
        $flow = $this->startConsent($job);
        $this->fakeGoogle($email, $token);
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertStatus(303);
    }

    private function review(string $id): array
    {
        $response = $this->get('/operator/requests/'.$id, $this->signInOperator())->assertOk();
        preg_match('/name="source_review_token" value="([a-f0-9]{64})"/', $response->getContent(), $match);
        $this->assertCount(2, $match);
        return ['source_review_token' => $match[1]];
    }

    private function selection(): array
    {
        return ['destination' => 'destination@example.com', 'folders' => ['Selected folder']];
    }

    public function test_invitation_has_no_preselected_account_and_recipient_sees_only_supported_providers(): void
    {
        $this->get('/operator/invitations/new', $this->signInOperator())->assertOk()
            ->assertDontSee('name="source_email"', false)->assertDontSee('name="provider"', false);
        $this->post('/operator/invites', ['name' => 'Legacy form', 'provider' => 'google', 'source_email' => 'ignored@example.com'], $this->signInOperator())->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['name' => 'Legacy form', 'expected_source_email' => null]);
        $job = $this->invitation();
        $this->assertNull($job->expected_source_email);
        $this->get('/operator/requests/'.$job->id.'/links', $this->signInOperator())->assertSee('Chosen by the recipient');
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertSee('Source provider')->assertSee('value="google"', false)
            ->assertDontSee('value="microsoft"', false)->assertDontSee(self::FIRST);
    }

    public function test_any_verified_google_mailbox_can_connect_but_operator_approval_is_still_required(): void
    {
        $job = $this->invitation();
        $this->connect($job, 'SECOND@EXAMPLE.COM', 'second-token');
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'status' => 'awaiting_start', 'google_authorized_email' => self::SECOND,
            'expected_source_email' => self::SECOND, 'queued_at' => null, 'test_job_scope' => null,
        ]);
        $this->get('/migration/'.$job->id)->assertSee('Connected mailbox:')->assertSee(self::SECOND);
        $this->get('/operator', $this->signInOperator())->assertSee(self::SECOND);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertSee('Connected source mailbox:')->assertSee(self::SECOND);
        $claim = ['id' => $job->id, 'action' => 'claim-queued-google', '--attempt' => (string) Str::uuid()];
        $this->artisan('migrator:imap-test', $claim)->assertExitCode(1);
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $this->assertSame(self::SECOND, json_decode($scope, true)['source']);
        $this->artisan('migrator:next-test')->expectsOutput($job->id)->assertExitCode(0);
        $this->artisan('migrator:imap-test', $claim + ['--scope-hash' => hash('sha256', $scope)])
            ->expectsOutput('second-token')->assertExitCode(0);
    }

    public function test_offline_consent_stores_refresh_secret_encrypted_and_reconnect_removes_it(): void
    {
        $job = $this->invitation();
        $flow = $this->startConsent($job);
        $this->assertSame('offline', $flow['access_type']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'access-fixture', 'expires_in' => 3600,
                'refresh_token' => 'private-refresh-fixture', 'refresh_token_expires_in' => 7200,
                'scope' => 'openid email https://mail.google.com/',
            ]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => self::SECOND, 'email_verified' => true]),
        ]);
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertStatus(303);
        $connection = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertNotSame('private-refresh-fixture', $connection->google_refresh_token);
        $this->assertSame('private-refresh-fixture', Crypt::decryptString($connection->google_refresh_token));
        $this->assertNotNull($connection->google_connection_id);
        $this->get('/migration/'.$job->id)->assertOk()->assertDontSee('private-refresh-fixture');
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertDontSee('private-refresh-fixture');
        $this->startConsent($job);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'google_refresh_token' => null, 'google_connection_id' => null,
        ]);
    }

    public function test_provider_validation_does_not_invalidate_an_existing_connection(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::SECOND);
        $ciphertext = DB::table('migration_requests')->where('id', $job->id)->value('google_token');
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'microsoft'])->assertSessionHasErrors('provider');
        $this->post('/migration/'.$job->id.'/authorize', [])->assertSessionHasErrors('provider');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start', 'google_token' => $ciphertext]);
    }

    public function test_separate_recipients_cannot_mix_accounts_tokens_or_scopes(): void
    {
        foreach ([self::FIRST => 'first-token', self::SECOND => 'second-token'] as $source => $token) {
            $job = $this->invitation();
            $this->connect($job, $source, $token);
            $this->post('/operator/requests/'.$job->id.'/start',
                $this->selection() + $this->review($job->id) + ['source_email' => 'tampered@example.com'], $this->signInOperator())->assertStatus(303);
            $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
            $this->assertSame($source, json_decode($scope, true)['source']);
            $this->artisan('migrator:imap-test', [
                'id' => $job->id, 'action' => 'claim-queued-google', '--attempt' => (string) Str::uuid(),
                '--scope-hash' => hash('sha256', $scope),
            ])->expectsOutput($token)->assertExitCode(0);
        }
    }

    public function test_switching_accounts_removes_queue_and_scope_and_requires_a_fresh_review(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::FIRST, 'first-token');
        $oldReview = $this->review($job->id);
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $oldReview, $this->signInOperator())->assertStatus(303);
        $oldScope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $this->get('/migration/'.$job->id)->assertSee('Migration queued')->assertSee('Reconnect Google mailbox');
        $this->get('/embed/'.Crypt::decryptString($job->operator_invitation_token))->assertSee('View migration status');
        $flow = $this->startConsent($job);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'status' => 'awaiting_authorization', 'expected_source_email' => null,
            'google_authorized_email' => null, 'google_token' => null, 'test_job_scope' => null,
            'destination_password' => null, 'queued_at' => null,
        ]);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-queued-google',
            '--scope-hash' => hash('sha256', $oldScope), '--attempt' => (string) Str::uuid()])->assertExitCode(1);
        $this->fakeGoogle(self::SECOND, 'second-token');
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertStatus(303);
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $oldReview, $this->signInOperator())->assertConflict();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start', 'test_job_scope' => null]);
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $this->assertSame(self::SECOND, json_decode($scope, true)['source']);
    }

    public function test_attempt_without_recoverable_original_identity_cannot_select_a_new_mailbox(): void
    {
        $job = $this->invitation();
        \App\Support\MigrationAttempt::record((string) Str::uuid(), $job->id,
            ['max_seconds' => 900, 'max_bytes' => 1, 'renewable' => false]);
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertConflict();
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_retry_rejects_a_different_mailbox_and_accepts_the_original_without_auto_start(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::FIRST);
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-queued-google', '--attempt' => $attempt, '--scope-hash' => hash('sha256', $scope)])->assertExitCode(0);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'failed', '--attempt' => $attempt, '--reason' => 'transfer_limit'])->assertExitCode(0);
        $this->post('/operator/requests/'.$job->id.'/reauthorize', [], $this->signInOperator())->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('Reconnect to resume')->assertSee(self::FIRST)->assertDontSee('Source provider')->assertDontSee('choose a different Google mailbox');
        $start = function () use ($job) {
            $response = $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertStatus(303);
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
            return $query;
        };
        $flow = $start();
        $this->fakeGoogle(self::SECOND, 'wrong-account-token');
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertStatus(303)->assertSessionHas('google_errors.'.$job->id);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_authorization', 'google_authorized_email' => null, 'google_token' => null, 'google_refresh_token' => null]);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('That Google account was not connected.')->assertSee(self::FIRST)->assertSee('role="alert"', false)->assertSee('data-poll="true"', false);
        // An intervening background request or page refresh must not consume the error.
        $this->get('/embed/'.Crypt::decryptString($job->operator_invitation_token))->assertOk();
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('That Google account was not connected.');
        $another = $this->invitation();
        $this->get('/invite/'.Crypt::decryptString($another->operator_invitation_token))->assertStatus(303);
        $this->get('/migration/'.$another->id)->assertOk()->assertDontSee('That Google account was not connected.');
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertNotFound();
        $flow = $start();
        $this->get('/migration/'.$job->id)->assertOk()->assertDontSee('That Google account was not connected.');
        $this->fakeGoogle(strtoupper(self::FIRST), 'same-account-token');
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_start', 'google_authorized_email' => self::FIRST, 'queued_at' => null]);
        $this->assertNull(session('google_errors.'.$job->id));
        $this->assertSame(self::FIRST, SourceMailbox::retrySource($job->id));
        $this->get('/migration/'.$job->id)->assertDontSee('choose a different Google mailbox');
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Resume migration')
            ->assertSee('Selected folder')->assertSee('destination@example.com')->assertDontSee('name="folders[]"', false)->assertDontSee('id="destination"', false);
        $this->post('/operator/requests/'.$job->id.'/start', $this->review($job->id) + [
            'destination' => 'wrong@example.com', 'folders' => ['Wrong folder'],
        ], $this->signInOperator())->assertStatus(303);
        $this->assertSame(json_decode($scope, true), json_decode(DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope'), true));
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertStatus(303);
        $this->assertSame(self::FIRST, SourceMailbox::retrySource($job->id));
    }

    public function test_resume_of_one_time_destination_only_requires_its_password_again(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::FIRST);
        $this->post('/operator/requests/'.$job->id.'/start', $this->review($job->id) + [
            'destination' => 'new', 'host' => 'mx.example.com', 'login' => 'original-user',
            'password' => 'one-time-password', 'folders' => ['Selected folder'],
        ], $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $attempt = (string) Str::uuid();
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-queued-google', '--attempt' => $attempt, '--scope-hash' => hash('sha256', $scope)])->assertExitCode(0);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'failed', '--attempt' => $attempt])->assertExitCode(0);
        $this->post('/operator/requests/'.$job->id.'/reauthorize', [], $this->signInOperator())->assertStatus(303);
        $response = $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $flow);
        $this->fakeGoogle(self::FIRST);
        $this->get('/oauth/google/callback?state='.$flow['state'].'&code=fixture')->assertStatus(303);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Resume migration')->assertSee('original-user')->assertSee('Destination password')->assertDontSee('name="folders[]"', false);
        $this->post('/operator/requests/'.$job->id.'/start', $this->review($job->id), $this->signInOperator())->assertSessionHasErrors('password');
        $this->post('/operator/requests/'.$job->id.'/start', $this->review($job->id) + [
            'password' => 'fresh-password', 'host' => 'wrong.example.com', 'login' => 'wrong-user', 'save_destination' => true,
        ], $this->signInOperator())->assertStatus(303);
        $queued = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertSame(json_decode($scope, true), json_decode($queued->test_job_scope, true));
        $this->assertSame('fresh-password', Crypt::decryptString($queued->destination_password));
        $this->assertDatabaseCount('saved_destinations', 0);
    }

    public function test_old_invitation_address_and_deployment_default_do_not_lock_account_selection(): void
    {
        $job = $this->invitation();
        DB::table('migration_requests')->where('id', $job->id)->update([
            'expected_source_email' => self::FIRST,
            'test_job_scope' => json_encode(['source' => self::FIRST]),
        ]);
        config(['google-oauth.test_email' => 'legacy-default@example.com', 'migrator.test_google_sources' => 'legacy-default@example.com']);
        $this->connect($job, self::SECOND);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'google_authorized_email' => self::SECOND,
            'expected_source_email' => self::SECOND, 'status' => 'awaiting_start', 'test_job_scope' => null]);
    }

    public function test_unverified_invalid_email_and_missing_mail_scope_are_rejected(): void
    {
        foreach ([[self::SECOND, false, 'https://mail.google.com/'], ['not-an-email', true, 'https://mail.google.com/'], [self::SECOND, true, 'openid email']] as [$email, $verified, $scope]) {
            $job = $this->invitation();
            $flow = $this->startConsent($job);
            $this->fakeGoogle($email, 'fixture-token', $verified, $scope);
            $callback = '/oauth/google/callback?state='.$flow['state'].'&code=fixture';
            $this->get($callback)->assertStatus(303)->assertSessionHas('google_errors.'.$job->id);
            $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'awaiting_authorization',
                'google_token' => null, 'google_authorized_email' => null]);
            $this->get($callback)->assertNotFound();
        }
    }

    public function test_flow_state_cannot_be_reused_for_another_invitation(): void
    {
        $first = $this->invitation();
        $firstFlow = $this->startConsent($first);
        $second = $this->invitation();
        $secondFlow = $this->startConsent($second);
        $this->fakeGoogle(self::SECOND);
        $this->get('/oauth/google/callback?state='.$firstFlow['state'].'&code=fixture')->assertNotFound();
        Http::assertNothingSent();
        $this->get('/oauth/google/callback?state='.$secondFlow['state'].'&code=fixture')->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $first->id, 'google_token' => null]);
        $this->assertDatabaseHas('migration_requests', ['id' => $second->id, 'google_authorized_email' => self::SECOND]);
    }

    public function test_reconnect_is_available_with_fresh_consent_and_denial_allows_another_attempt(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::FIRST);
        $this->get('/migration/'.$job->id)->assertSee('Reconnect Google mailbox');
        $this->get('/embed/'.Crypt::decryptString($job->operator_invitation_token))->assertSee('View migration status');
        $flow = $this->startConsent($job);
        $this->get('/oauth/google/callback?state='.$flow['state'].'&error=access_denied')->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertSee('Continue')->assertSee('Source provider');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'google_token' => null]);
    }

    public function test_worker_refuses_a_connection_or_scope_different_from_operator_review(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::FIRST);
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $ciphertext = DB::table('migration_requests')->where('id', $job->id)->value('google_token');
        DB::table('migration_requests')->where('id', $job->id)->update(['google_authorized_email' => self::SECOND]);
        $claim = ['id' => $job->id, 'action' => 'claim-queued-google', '--attempt' => (string) Str::uuid()];
        $this->artisan('migrator:imap-test', $claim + ['--scope-hash' => hash('sha256', $scope)])->assertExitCode(1);
        $tampered = json_decode($scope, true);
        $tampered['source'] = self::SECOND;
        DB::table('migration_requests')->where('id', $job->id)->update([
            'google_authorized_email' => self::FIRST, 'test_job_scope' => json_encode($tampered),
        ]);
        $this->artisan('migrator:imap-test', $claim + ['--scope-hash' => hash('sha256', json_encode($tampered))])->assertExitCode(1);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'google_token' => $ciphertext]);
        $this->assertDatabaseCount('migration_attempts', 0);
    }

    public function test_google_does_not_need_any_account_configured_in_app_settings(): void
    {
        config(['google-oauth.test_email' => null, 'migrator.test_google_sources' => '']);
        $this->assertTrue(GoogleConsentController::enabled());
        $job = $this->invitation();
        $this->connect($job, self::SECOND);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'google_authorized_email' => self::SECOND]);
        $this->artisan('migrator:invite', ['--google' => true])->assertExitCode(0);
        $this->artisan('migrator:invite', ['--google' => true, '--source' => self::FIRST])->assertExitCode(1);
    }

    public function test_start_requires_review_of_the_current_connection_even_for_the_same_email(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::FIRST, 'first-token');
        $oldReview = $this->review($job->id);
        $this->connect($job, self::FIRST, 'renewed-token');
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $oldReview, $this->signInOperator())->assertConflict();
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection(), $this->signInOperator())->assertConflict();
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-queued-google',
            '--attempt' => (string) Str::uuid(), '--scope-hash' => hash('sha256', $scope)])->expectsOutput('renewed-token')->assertExitCode(0);
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertNotFound();
        $this->get('/migration/'.$job->id)->assertSee('Migration in progress')->assertDontSee('Reconnect Google mailbox');
    }

    public function test_worker_winning_reconnect_race_cannot_be_overwritten(): void
    {
        $job = $this->invitation();
        $this->connect($job, self::FIRST, 'claimed-token');
        $this->post('/operator/requests/'.$job->id.'/start', $this->selection() + $this->review($job->id), $this->signInOperator())->assertStatus(303);
        $scope = DB::table('migration_requests')->where('id', $job->id)->value('test_job_scope');
        $raced = false;
        $result = null;
        DB::listen(function ($query) use (&$raced, &$result, $job, $scope): void {
            if (! $raced && str_contains($query->sql, 'select "id" from "migration_requests"')) {
                $raced = true;
                $result = \Illuminate\Support\Facades\Artisan::call('migrator:imap-test', [
                    'id' => $job->id, 'action' => 'claim-queued-google', '--attempt' => (string) Str::uuid(),
                    '--scope-hash' => hash('sha256', $scope),
                ]);
            }
        });
        $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertNotFound();
        $this->assertTrue($raced);
        $this->assertSame(0, $result);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_running', 'google_token' => null]);
    }
}
