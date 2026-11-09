<?php

namespace Tests;

use App\Support\MicrosoftImapFolders;
use App\Support\MicrosoftOAuth;
use App\Support\SourceConnection;
use App\Support\SourceMailbox;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class MicrosoftSourceTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private const TENANT = '12345678-1234-1234-1234-123456789abc';
    private const CLIENT = '87654321-1234-1234-1234-123456789abc';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://localhost', 'migrator.start_policy' => 'manual',
            'migrator.preflight_required' => true, 'microsoft-oauth.tenant_id' => self::TENANT,
            'microsoft-oauth.client_id' => self::CLIENT, 'microsoft-oauth.client_secret' => 'fixture',
        ]);
        Http::preventStrayRequests();
    }

    private function authorize(array $invite): array
    {
        $this->get('/invite/'.$invite['token'])->assertStatus(303);
        $this->get('/migration/'.$invite['id'])->assertSee('Microsoft 365 / Exchange Online');
        $location = $this->post('/migration/'.$invite['id'].'/authorize', ['provider' => 'microsoft'])->assertStatus(303)->headers->get('Location');
        $this->assertStringStartsWith(MicrosoftOAuth::endpoint('authorize').'?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('https://localhost/oauth/microsoft/callback', $query['redirect_uri']);
        $this->assertStringContainsString(MicrosoftOAuth::SCOPE, $query['scope']);
        return $query;
    }

    private function token(string $nonce): array
    {
        $claims = [
            'iss' => 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0',
            'aud' => self::CLIENT, 'tid' => self::TENANT, 'nonce' => $nonce,
            'exp' => now()->addHour()->timestamp, 'preferred_username' => 'Source@example.com',
        ];
        $payload = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return ['access_token' => 'microsoft-access', 'refresh_token' => 'microsoft-refresh',
            'expires_in' => 3600, 'scope' => MicrosoftOAuth::SCOPE, 'id_token' => 'fixture.'.$payload.'.signature'];
    }

    public function test_consent_renewal_and_approved_exchange_worker_claim(): void
    {
        $invite = TestInvitation::issue('manual', true);
        $id = $invite['id'];
        $query = $this->authorize($invite);
        Http::fake([MicrosoftOAuth::endpoint('token') => Http::sequence()
            ->push($this->token($query['nonce']))
            ->push(['access_token' => 'renewed-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600, 'scope' => MicrosoftOAuth::SCOPE])]);
        $callback = '/oauth/microsoft/callback?state='.$query['state'].'&code=fixture';
        $this->get($callback)->assertStatus(303);
        $this->get($callback)->assertNotFound();
        $job = DB::table('migration_requests')->find($id);
        $this->assertSame('awaiting_start', $job->status);
        $this->assertSame('source@example.com', $job->google_authorized_email);
        $this->assertSame('microsoft-access', Crypt::decryptString($job->google_token));
        Http::assertSent(fn ($request) => $request['grant_type'] === 'authorization_code'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);

        DB::table('migration_requests')->where('id', $id)->update(['google_token_expires_at' => now()->subMinute()]);
        $job = app(SourceConnection::class)->fresh($id);
        $this->assertSame('rotated-refresh', Crypt::decryptString($job->google_refresh_token));
        $this->assertSame('renewed-access', Crypt::decryptString($job->google_token));
        Http::assertSent(fn ($request) => $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'microsoft-refresh' && $request['scope'] === MicrosoftOAuth::SCOPE);

        $this->mock(MicrosoftImapFolders::class)->shouldReceive('discover')->with('source@example.com', 'renewed-access')
            ->once()->andReturn([['name' => 'INBOX', 'delimiter' => '/', 'selectable' => true]]);
        $this->signInOperator();
        $this->post('/operator/requests/'.$id.'/start', [
            'source_review_token' => SourceMailbox::reviewToken($id, $job),
            'destination' => 'new', 'host' => 'mx.example.com', 'login' => 'destination@example.com',
            'password' => 'destination-fixture', 'folders' => ['INBOX'],
        ])->assertStatus(303);
        $job = DB::table('migration_requests')->find($id);
        $scope = json_decode($job->test_job_scope, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('microsoft', $scope['source_provider']);
        $this->assertSame(MicrosoftOAuth::HOST, $scope['source_host']);
        $this->assertFalse(SourceConnection::validScope(array_replace($scope, ['source_host' => 'other.example.com'])));
        $args = ['id' => $id, '--scope-hash' => hash('sha256', $job->test_job_scope)];
        $preflight = (string) Str::uuid();
        $this->artisan('migrator:imap-test', $args + ['action' => 'claim-preflight-google', '--attempt' => $preflight])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'heartbeat', '--attempt' => $preflight, '--phase' => 'preview'])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'progress', '--attempt' => $preflight, '--total' => '3'])->assertSuccessful();
        $this->artisan('migrator:imap-test', $args + ['action' => 'preflight-succeeded', '--attempt' => $preflight])->assertSuccessful();
        $this->post('/operator/requests/'.$id.'/preflight/approve', ['preflight_id' => $preflight])->assertStatus(303);
        $this->artisan('migrator:imap-test', $args + ['action' => 'claim-queued-google', '--attempt' => (string) Str::uuid()])->assertSuccessful();
    }

    public function test_callback_rejects_wrong_state_and_nonce_without_connecting(): void
    {
        $invite = TestInvitation::issue('manual', true);
        $query = $this->authorize($invite);
        Http::fake([MicrosoftOAuth::endpoint('token') => Http::response($this->token('wrong-nonce'))]);
        $this->get('/oauth/microsoft/callback?state=wrong&code=fixture')->assertNotFound();
        Http::assertNothingSent();
        $this->get('/oauth/microsoft/callback?state='.$query['state'].'&code=fixture')->assertStatus(303);
        $this->assertDatabaseHas('migration_requests', [
            'id' => $invite['id'], 'status' => 'awaiting_authorization', 'google_token' => null, 'google_refresh_token' => null,
        ]);
    }
}
