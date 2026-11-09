<?php

namespace Tests;

use App\Support\CustomOAuthSource;
use App\Support\ImapEndpoint;
use App\Support\SourceConnection;
use App\Support\SourceMailbox;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class CustomOAuthSourceTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private const SETTINGS = '/operator/settings/source-providers/custom-oauth';
    private const PROFILE = [
        'name' => 'Example Mail', 'issuer' => 'https://auth.example.com',
        'authorize_url' => 'https://auth.example.com/authorize', 'token_url' => 'https://auth.example.com/token',
        'userinfo_url' => 'https://auth.example.com/userinfo', 'host' => 'imap.example.com',
        'client_id' => 'example-client', 'oauth_client_secret' => 'private-client-secret',
        'scopes' => 'mail offline_access', 'enabled' => 1,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://localhost', 'migrator.start_policy' => 'manual', 'migrator.preflight_required' => true]);
        Http::preventStrayRequests();
    }

    private function addProfile(): object
    {
        $this->signInOperator();
        $this->post(self::SETTINGS, self::PROFILE)->assertStatus(303);
        return DB::table('custom_oauth_sources')->first();
    }

    private function start(object $profile): array
    {
        $invite = TestInvitation::issue('manual', true);
        $this->get('/invite/'.$invite['token'])->assertStatus(303);
        $this->get('/migration/'.$invite['id'])->assertSee($profile->name);
        $location = '/migration/'.$invite['id'].'/oauth/continue';
        $this->post('/migration/'.$invite['id'].'/authorize', ['provider' => 'oauth-'.$profile->id])->assertRedirect($location);
        $this->get($location)->assertOk()->assertSee('Sign in with '.$profile->name);
        parse_str(parse_url(session('custom_oauth_continue.url'), PHP_URL_QUERY), $params);
        $this->assertSame(CustomOAuthSource::callbackUrl($profile), $params['redirect_uri']);
        $this->assertSame('openid email mail offline_access', $params['scope']);
        $this->assertSame('S256', $params['code_challenge_method']);
        return [$invite['id'], $params];
    }

    private function token(array $params): array
    {
        $claims = [
            'iss' => self::PROFILE['issuer'], 'aud' => self::PROFILE['client_id'], 'sub' => 'account-1',
            'nonce' => $params['nonce'], 'exp' => now()->addHour()->timestamp,
        ];
        $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return ['access_token' => 'access-token', 'refresh_token' => 'refresh-token',
            'expires_in' => 3600, 'id_token' => 'fixture.'.$payload.'.signature'];
    }

    public function test_custom_consent_refresh_and_approved_worker_claim_keep_identity_and_endpoint_pinned(): void
    {
        $profile = $this->addProfile();
        $this->assertSame(self::PROFILE['oauth_client_secret'], Crypt::decryptString($profile->client_secret));
        $this->get(self::SETTINGS.'/'.$profile->id.'/edit')->assertSee('/oauth/custom/'.$profile->id.'/callback')
            ->assertDontSee(self::PROFILE['oauth_client_secret']);
        [$id, $params] = $this->start($profile);
        $this->mock(ImapEndpoint::class)->shouldReceive('resolve')->with('auth.example.com')->andReturn('8.8.8.8');
        Http::fake([
            self::PROFILE['token_url'] => Http::sequence()->push($this->token($params))
                ->push(['access_token' => 'new-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600]),
            self::PROFILE['userinfo_url'] => Http::response(['email' => 'source@example.com', 'email_verified' => true, 'sub' => 'account-1']),
        ]);
        $wrong = (string) Str::uuid();
        DB::table('custom_oauth_sources')->insert(array_replace((array) $profile, ['id' => $wrong, 'name' => 'Other Provider']));
        $this->get('/oauth/custom/'.$wrong.'/callback?state='.$params['state'].'&code=fixture')->assertNotFound();
        Http::assertNothingSent();
        $callback = '/oauth/custom/'.$profile->id.'/callback?state='.$params['state'].'&code=fixture';
        $this->get($callback)->assertStatus(303);
        $this->get($callback)->assertNotFound();
        Http::assertSent(fn ($request) => $request->url() === self::PROFILE['token_url']
            && $request['grant_type'] === 'authorization_code'
            && $request['client_secret'] === self::PROFILE['oauth_client_secret']
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'status' => 'awaiting_start', 'oauth_subject' => 'account-1', 'google_authorized_email' => 'source@example.com']);

        $this->post(self::SETTINGS.'/'.$profile->id, ['name' => $profile->name, 'enabled' => 0, 'host' => 'wrong.example.com'])->assertStatus(303);
        $this->assertDatabaseHas('custom_oauth_sources', ['id' => $profile->id, 'enabled' => false, 'host' => $profile->host]);
        DB::table('migration_requests')->where('id', $id)->update([
            'google_token_expires_at' => now()->subMinute(),
            'source_folders' => json_encode(['mailboxes' => [['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true]]]),
        ]);
        $job = app(SourceConnection::class)->fresh($id);
        $this->assertSame('rotated-refresh', Crypt::decryptString($job->google_refresh_token));
        $this->assertSame('new-access', Crypt::decryptString($job->google_token));
        $this->signInOperator();
        $this->post('/operator/requests/'.$id.'/start', [
            'source_review_token' => SourceMailbox::reviewToken($id, $job), 'destination' => 'new',
            'host' => 'mx.example.com', 'login' => 'destination@example.com', 'password' => 'fixture', 'folders' => ['INBOX'],
        ])->assertStatus(303);
        $job = DB::table('migration_requests')->find($id);
        $scope = json_decode($job->test_job_scope, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($profile->host, $scope['source_host']);
        $this->assertSame('account-1', $scope['source_subject']);
        $this->assertFalse(SourceConnection::validScope(array_replace($scope, ['source_host' => 'wrong.example.com'])));
        $this->assertFalse(SourceConnection::matchesScope($job, array_replace($scope, ['source_subject' => 'other-account'])));
        $args = ['id' => $id, '--scope-hash' => hash('sha256', $job->test_job_scope)];
        $preflight = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $args + ['action' => 'claim-preflight-google', '--attempt' => $preflight])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'heartbeat', '--attempt' => $preflight, '--phase' => 'preview'])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'progress', '--attempt' => $preflight, '--total' => '3'])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'preflight-succeeded', '--attempt' => $preflight])->assertSuccessful();
        $this->post('/operator/requests/'.$id.'/preflight/approve', ['preflight_id' => $preflight])->assertStatus(303);
        $this->artisan('migrator:imap-test', $args + ['action' => 'claim-queued-google', '--attempt' => (string) Str::uuid()])->assertSuccessful();
    }

    public function test_profile_admin_access_and_private_token_endpoint_rejection(): void
    {
        $this->signInOperator('operator');
        $this->get(self::SETTINGS.'/new')->assertForbidden();
        $this->post(self::SETTINGS, self::PROFILE)->assertForbidden();
        $this->signInOperator();
        $this->post(self::SETTINGS, array_replace(self::PROFILE, ['token_url' => 'https://127.0.0.1/token']))->assertSessionHasErrors('token_url');
        $this->assertArrayNotHasKey('oauth_client_secret', session()->getOldInput());
        $profile = $this->addProfile();
        [$id, $params] = $this->start($profile);

        $this->app->instance(ImapEndpoint::class, new class extends ImapEndpoint {
            protected function records(string $host): array
            {
                return [['ip' => '8.8.8.8'], ['ip' => '127.0.0.1']];
            }
        });
        Http::fake();
        $this->get('/oauth/custom/'.$profile->id.'/callback?state='.$params['state'].'&code=fixture')->assertStatus(303);
        Http::assertNothingSent();
        $this->assertDatabaseHas('migration_requests', ['id' => $id, 'status' => 'awaiting_authorization', 'google_token' => null]);
    }
}
