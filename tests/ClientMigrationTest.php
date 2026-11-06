<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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

    public function test_google_browser_consent_requires_manual_claim_and_consumes_token_once(): void
    {
        $this->configureGoogle();
        $job = $this->invite('manual', true);
        $status = '/migration/'.$job->id;

        $this->post($status.'/google')->assertNotFound();
        $this->get($job->link)->assertStatus(303);
        $this->get($status)->assertSee('Connect your Google mailbox')->assertDontSee('Simulate Google');
        $this->post($status.'/mock/google')->assertConflict();
        $response = $this->post($status.'/google')->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame('https://localhost/oauth/google/callback', $params['redirect_uri']);
        $this->assertSame('online', $params['access_type']);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fixture-token',
                'expires_in' => 3600,
                'scope' => 'openid https://mail.google.com/',
            ]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'email' => 'test@example.com',
                'email_verified' => true,
            ]),
        ]);
        $this->get('/oauth/google/callback?state=wrong&code=fixture')->assertNotFound();
        Http::assertNothingSent();
        $callback = '/oauth/google/callback?state='.$params['state'].'&code=fixture';
        $this->get($callback)->assertStatus(303)->assertHeader('Location', $status);
        $this->get($callback)->assertNotFound();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
        $this->get($status)->assertSee('Google mailbox connected')->assertSee('Waiting for operator approval')
            ->assertDontSee('Authorize the Google test mailbox');
        $this->get('/embed/'.basename($job->link))->assertSee('Google mailbox connected')
            ->assertDontSee('Connect Google');
        $this->travel(56)->minutes();
        $this->get($status)->assertSee('Reconnect your Google mailbox')->assertDontSee('Google mailbox connected');
        $this->travelBack();
        $encrypted = DB::table('migration_requests')->where('id', $job->id)->value('google_token');
        $this->assertNotSame('fixture-token', $encrypted);
        $this->assertSame('fixture-token', Crypt::decryptString($encrypted));

        $this->artisan('migrator:start', ['id' => $job->id])->assertExitCode(1);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim'])->assertExitCode(1);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-google'])
            ->expectsOutput('fixture-token')->assertExitCode(0);
        $this->assertDatabaseHas('migration_requests', ['id' => $job->id, 'status' => 'test_running', 'google_token' => null]);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-google'])->assertExitCode(1);
    }

    public function test_google_browser_consent_rejects_a_different_google_account(): void
    {
        $this->configureGoogle();
        config(['migrator.start_policy' => 'automatic']);
        $this->artisan('migrator:invite', ['--google' => true])->assertExitCode(1);
        $job = $this->invite('manual', true);
        $status = '/migration/'.$job->id;
        $this->get($job->link)->assertStatus(303);
        $response = $this->post($status.'/google')->assertStatus(303);
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'fixture-token', 'expires_in' => 3600, 'scope' => 'https://mail.google.com/',
            ]),
            'openidconnect.googleapis.com/v1/userinfo' => Http::response([
                'email' => 'different@example.com', 'email_verified' => true,
            ]),
        ]);
        $this->get('/oauth/google/callback?state='.$params['state'].'&code=fixture')->assertStatus(303);
        $this->get($status)->assertSee('Google authorization failed');
        $this->assertDatabaseHas('migration_requests', [
            'id' => $job->id, 'status' => 'awaiting_authorization', 'google_token' => null,
        ]);
    }

    public function test_operator_controls_manual_queue_and_embed_is_read_only(): void
    {
        $this->configureGoogle();
        config(['migrator.operator_login' => 'operator@example.com']);
        $job = $this->invite('manual', true);
        $embed = '/embed/'.basename($job->link);
        $this->get($embed)->assertOk()->assertSee('Google authorization needed')
            ->assertSee('target="_blank"', false)
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors https://portal.arcanetechct.com");
        $this->post($embed)->assertMethodNotAllowed();
        $this->get('/operator')->assertForbidden();
        $this->get('/operator', ['Tailscale-User-Login' => 'other@example.com'])->assertForbidden();
        $headers = ['Tailscale-User-Login' => 'operator@example.com'];
        $this->get('/operator', $headers)->assertOk()->assertSee('Create Google test invitation');
        $this->post('/operator/invites', [], $headers)->assertSessionHasErrors('name');
        $created = $this->post('/operator/invites', ['name' => 'Adam Test copy'], $headers)->assertStatus(303);
        $links = $created->headers->get('Location');
        $this->get($links)->assertForbidden();
        $linkPage = $this->get($links, $headers)->assertOk()->assertSee('Adam Test copy')->assertSee('Copy iframe URL');
        preg_match('#https://localhost/embed/([a-f0-9]{64})#', $linkPage->getContent(), $match);
        $this->assertCount(2, $match);
        $this->get($links, $headers)->assertSee('/embed/'.$match[1])->assertSee('/invite/'.$match[1]);
        $this->get('/operator', $headers)->assertSee('Adam Test copy')->assertSee('View links')->assertDontSee($match[1]);
        $namedId = explode('/', $links)[3];
        $this->assertDatabaseHas('migration_requests', ['id' => $namedId, 'invitation_hash' => hash('sha256', $match[1])]);
        $this->artisan('migrator:revoke', ['id' => $namedId])->assertExitCode(0);
        $this->get($links, $headers)->assertNotFound();
        $start = '/operator/requests/'.$job->id.'/start';
        $this->post($start, [], $headers)->assertConflict();

        DB::table('migration_requests')->where('id', $job->id)->update([
            'status' => 'awaiting_start',
            'google_token' => Crypt::encryptString('fixture-token'),
            'google_token_expires_at' => now()->addHour(),
        ]);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-queued-google'])->assertExitCode(1);
        $this->post($start)->assertForbidden();
        $this->post($start, [], $headers)->assertStatus(303);
        $this->post($start, [], $headers)->assertConflict();
        $this->get($embed)->assertSee('Queued');
        $this->artisan('migrator:next-test')->expectsOutput($job->id)->assertExitCode(0);
        $this->artisan('migrator:imap-test', ['id' => $job->id, 'action' => 'claim-queued-google'])
            ->expectsOutput('fixture-token')->assertExitCode(0);
        $this->get($embed)->assertSee('Copy in progress');

        $result = ['id' => $job->id, 'action' => 'succeeded', '--copied' => '1', '--skipped' => '7'];
        $this->artisan('migrator:imap-test', $result + ['--rerun-copied' => '1'])->assertExitCode(1);
        $this->artisan('migrator:imap-test', $result + ['--rerun-copied' => '0'])->assertExitCode(0);
        $this->get('/operator', $headers)->assertSee('1 copied · 7 skipped')
            ->assertSee('Rerun added no duplicates (0 copied)');
    }

    private function configureGoogle(): void
    {
        config([
            'app.url' => 'https://localhost',
            'google-oauth.client_id' => 'fixture.apps.googleusercontent.com',
            'google-oauth.client_secret' => 'fixture-secret',
            'google-oauth.test_email' => 'test@example.com',
        ]);
    }

    private function invite(string $policy, bool $google = false): object
    {
        config(['migrator.start_policy' => $policy]);
        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('migrator:invite', ['--google' => $google]));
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
