<?php

namespace Tests;

use App\Support\GoogleImapFolders;
use App\Support\MailboxConnection;
use App\Support\MigrationAttempt;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class RecipientExperienceTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://localhost', 'migrator.start_policy' => 'manual',
            'migrator.preflight_required' => true,
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com', 'google-oauth.client_secret' => 'fixture',
            'migrator.test_destinations' => '{"destination@example.com":"mx.example.com"}']);
        Http::preventStrayRequests();
        $this->mock(GoogleImapFolders::class)->shouldReceive('discover')->andReturn([
            ['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true],
        ])->byDefault();
    }

    private function job(string $status = 'awaiting_authorization'): object
    {
        $invite = TestInvitation::issue('manual', true, 'Recipient experience');
        $values = ['status' => $status];
        if ($status !== 'awaiting_authorization') {
            $values += ['google_connection_id' => (string) Str::uuid(),
                'google_authorized_email' => 'source@example.com', 'expected_source_email' => 'source@example.com',
                'google_token' => Crypt::encryptString('private-access'), 'google_token_expires_at' => now()->addHour(),
                'google_refresh_token' => Crypt::encryptString('private-refresh'),
                'test_job_scope' => json_encode(['source' => 'source@example.com', 'destination' => 'destination@example.com',
                    'destination_host' => 'mx.example.com', 'folders' => ['INBOX']])];
        }
        DB::table('migration_requests')->where('id', $invite['id'])->update($values);
        return DB::table('migration_requests')->where('id', $invite['id'])->first();
    }

    private function failRun(): object
    {
        $job = $this->job('test_running');
        $attempt = (string) Str::uuid();
        MigrationAttempt::record($attempt, $job->id);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'failed', '--attempt' => $attempt, '--reason' => 'copy_failed'])->assertExitCode(0);
        return $job;
    }

    private function provider(int $status = 200, string $error = ''): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response($status === 200 ? ['access_token' => 'renewed-access', 'expires_in' => 3600] : ['error' => $error], $status),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response(['email' => 'source@example.com', 'email_verified' => true]),
        ]);
    }

    public function test_direct_google_connection_uses_the_same_tab_and_lists_implemented_providers(): void
    {
        $job = $this->job();
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('Continue')->assertDontSee('target="_blank"', false)
            ->assertDontSee('opens in a new tab')->assertSee('<select', false)->assertSee('value="imap"', false)->assertSee('value="google"', false);
        $response = $this->post('/migration/'.$job->id.'/authorize', ['provider' => 'google'])->assertStatus(303);
        $this->assertStringStartsWith('https://accounts.google.com/', $response->headers->get('Location'));
    }

    public function test_recipient_can_leave_and_update_a_note_for_the_operator_before_copy(): void
    {
        $job = $this->job();
        $path = '/migration/'.$job->id;
        $this->post($path.'/note', ['recipient_note' => 'Please skip Spam'])->assertNotFound();
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get($path)->assertOk()->assertSee('Note for the migration operator')->assertSee('Save note');
        $this->post($path.'/note', ['recipient_note' => str_repeat('a', 2001)])->assertSessionHasErrors('recipient_note');
        $note = "Please skip Spam and only copy mail after January 2024.\n<script>alert(1)</script>";
        $this->post($path.'/note', ['recipient_note' => "  {$note}  "])->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'recipient_note' => $note]);
        $this->get($path)->assertOk()->assertSee('Your note was saved')->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>', false);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()
            ->assertSee('Recipient note')->assertSee('Please skip Spam')->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>', false);

        DB::table('migration_requests')->where('id', $job->id)->update(['status' => 'test_requested']);
        $this->post($path.'/note', ['recipient_note' => 'Change the date range'])->assertConflict();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'recipient_note' => $note]);
        $this->get($path)->assertOk()->assertSee('Your note to the migration operator')->assertDontSee('Save note');
    }

    public function test_recipient_can_clear_a_note_during_preflight(): void
    {
        $job = $this->job('preflight_ready');
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $path = '/migration/'.$job->id;
        $this->post($path.'/note', ['recipient_note' => 'Avoid older messages'])->assertStatus(303);
        $this->post($path.'/note', ['recipient_note' => '  '])->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'recipient_note' => null]);
    }

    public function test_connected_recipient_has_no_required_reconnect_and_portal_opens_existing_status_at_top_level(): void
    {
        $job = $this->job('awaiting_start');
        $token = Crypt::decryptString($job->operator_invitation_token);
        $this->get('/invite/'.$token)->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('You’re all set')->assertSee('Change connected mailbox')
            ->assertDontSee('<button type="submit">Reconnect', false)->assertDontSee('private-refresh')->assertDontSee('private-access');
        $this->get('/embed/'.$token)->assertOk()->assertSee('View migration status')->assertSee('target="_top"', false)
            ->assertDontSee('target="_blank"', false)->assertDontSee('Reconnect Google');
        Http::assertNothingSent();
    }

    public function test_retry_reuses_grant_and_queues_copy_only_after_preflight_passes(): void
    {
        $job = $this->failRun();
        $failed = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertSame($job->google_refresh_token, $failed->google_refresh_token);
        $this->assertNull($failed->google_token);
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertSee('Migration needs review')->assertDontSee('<button type="submit">Reconnect', false);
        $this->get('/operator/requests/'.$job->id, $this->signInOperator())->assertOk()->assertSee('Retry migration')->assertDontSee('Request fresh authorization');
        $draft = MailboxConnection::create([
            'provider' => 'imap', 'host' => 'mx.example.com', 'login' => 'destination@example.com',
            'security' => 'tls', 'encrypted_password' => Crypt::encryptString('fixture-destination'),
        ]);
        DB::table('migration_requests')->where('id', $job->id)->update(['destination_draft_id' => $draft->id]);
        $this->provider();
        $path = '/operator/requests/'.$job->id;
        $this->post($path.'/retry', ['auto_start_after_preflight' => 1], $this->signInOperator())->assertStatus(303);
        $this->post($path.'/retry', ['auto_start_after_preflight' => 1], $this->signInOperator())->assertConflict();
        $retried = DB::table('migration_requests')->where('id', $job->id)->first();
        $this->assertSame('preflight_requested', $retried->status);
        $this->assertSame($job->google_connection_id, $retried->google_connection_id);
        $this->assertSame($job->test_job_scope, $retried->test_job_scope);
        $this->assertNull($retried->approved_preflight_id);
        $this->get($path, $this->signInOperator())->assertSee('Copying starts automatically if these checks pass.');
        Http::assertSentCount(2);

        $check = (string) Str::uuid();
        $args = ['id' => $job->id, '--attempt' => $check];
        $this->artisan('migrator:imap-test', $args + ['action' => 'claim-preflight-google',
            '--scope-hash' => hash('sha256', $retried->test_job_scope)])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'heartbeat', '--phase' => 'preview'])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'progress', '--total' => '6'])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'preflight-succeeded'])->assertSuccessful();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id,
            'status' => 'test_requested', 'approved_preflight_id' => $check]);
    }

    public function test_temporary_renewal_problem_preserves_connection_and_does_not_request_recipient_consent(): void
    {
        $job = $this->failRun();
        $this->provider(503, 'temporarily_unavailable');
        $this->post('/operator/requests/'.$job->id.'/retry', [], $this->signInOperator())->assertStatus(303)
            ->assertSessionHasErrors(['retry' => 'Google could not be reached. Try again shortly.']);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_failed', 'google_refresh_token' => $job->google_refresh_token]);
    }

    public function test_revoked_or_expired_grant_requires_reconnect_instead_of_automatic_reuse(): void
    {
        $job = $this->failRun();
        $this->provider(400, 'invalid_grant');
        $path = '/operator/requests/'.$job->id;
        $this->post($path.'/retry', ['auto_start_after_preflight' => 1], $this->signInOperator())->assertStatus(303)
            ->assertSessionHasErrors('retry_source');
        $this->get($path, $this->signInOperator())->assertOk()->assertSee('Source access expired.')
            ->assertSee('Open invitation links')->assertDontSee('Retry migration');
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'google_refresh_token' => null, 'status' => 'awaiting_start']);
        $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertSee('Reconnect your Google mailbox')->assertSee('Reconnect Google mailbox');
    }

    public function test_expiry_clears_retained_grant_and_retry_is_operator_only(): void
    {
        $job = $this->failRun();
        $this->guestOperator()->post('/operator/requests/'.$job->id.'/retry')->assertRedirect('/operator/login');
        DB::table('migration_requests')->where('id', $job->id)->update(['expires_at' => now()]);
        \App\Support\GoogleCredentials::purgeExpired();
        $this->post('/operator/requests/'.$job->id.'/retry', [], $this->signInOperator())->assertConflict();
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'google_refresh_token' => null]);
    }

    public function test_reopening_invitation_after_session_loss_reuses_connected_mailbox(): void
    {
        $job = $this->job('awaiting_start');
        $token = Crypt::decryptString($job->operator_invitation_token);
        $this->get('/invite/'.$token)->assertStatus(303);
        $this->flushSession();
        $this->get('/invite/'.$token)->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('You’re all set')->assertDontSee('<button type="submit">Reconnect', false);
        Http::assertNothingSent();
    }

    public function test_expired_link_explains_recovery_without_exposing_its_token(): void
    {
        $job = $this->job();
        $token = Crypt::decryptString($job->operator_invitation_token);
        DB::table('migration_requests')->where('id', $job->id)->update(['expires_at' => now()]);
        $this->get('/invite/'.$token)->assertNotFound()->assertSee('This link is no longer available')
            ->assertSee('original invitation link')->assertDontSee($token);
    }

    public function test_waiting_review_pages_keep_polling_for_operator_actions(): void
    {
        foreach (['preflight_ready', 'test_failed', 'cancelled'] as $status) {
            $job = $this->job($status);
            $this->get('/invite/'.Crypt::decryptString($job->operator_invitation_token))->assertStatus(303);
            $this->get('/migration/'.$job->id)->assertOk()->assertSee('data-poll="true"', false);
        }
    }
    public function test_recipient_and_embed_use_branding_without_operator_navigation(): void
    {
        $job = $this->job();
        $token = Crypt::decryptString($job->operator_invitation_token);
        $this->get('/invite/'.$token)->assertStatus(303);
        $this->get('/migration/'.$job->id)->assertOk()->assertSee('recipient-brand')
            ->assertSee('Arcane Mail Migrator')->assertDontSee('aria-label="Main navigation"', false);
        $this->get('/embed/'.$token)->assertOk()->assertDontSee('<header', false)
            ->assertDontSee('<footer', false)->assertSee('target="_top"', false);
        $this->get('/not-a-valid-page')->assertNotFound()->assertSee('recipient-brand')
            ->assertSee('original invitation link')->assertDontSee('aria-label="Main navigation"', false);
    }

}
