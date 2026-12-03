<?php

namespace Tests;

use App\Models\Operator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

final class OperatorAuthenticationTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    public function test_header_identity_cannot_bypass_login_and_recipient_routes_remain_public(): void
    {
        $this->get('/operator', ['Tailscale-User-Login' => 'operator@example.com'])->assertRedirect('/operator/login');
        $this->getJson('/operator')->assertUnauthorized();
        $this->get('/operator/login')->assertOk()->assertSee('Operator sign in');
        $this->get('/up')->assertOk();
        $this->get('/invite/'.str_repeat('a', 64))->assertNotFound();
    }

    public function test_login_and_logout_and_session_rotation(): void
    {
        $this->signInOperator();
        $user = Auth::user();
        $this->guestOperator();
        $this->get('/operator')->assertRedirect('/operator/login');
        $oldSession = session()->getId();
        $this->post('/operator/login', ['email' => strtoupper($user->email), 'password' => 'fixture-password-for-tests'])
            ->assertRedirect('/operator');
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($oldSession, session()->getId());
        $this->get('/operator/overview')->assertOk()->assertSee('Sign out');
        $this->post('/operator/logout')->assertRedirect('/operator/login');
        $this->get('/operator')->assertRedirect('/operator/login');
        $this->assertGuest();
    }

    public function test_operator_role_cannot_read_or_change_admin_settings(): void
    {
        $this->signInOperator('operator');
        $this->get('/operator/overview')->assertOk()->assertDontSee('>Settings</a>', false);
        foreach (['/operator/settings', '/operator/settings/notifications'] as $path) {
            $this->get($path)->assertForbidden();
        }
        $this->post('/operator/settings/notifications', [])->assertForbidden();
        $this->post('/operator/settings/notifications/test')->assertForbidden();
        $this->assertDatabaseCount('notification_settings', 0);
        $this->get('/operator/invitations/new')->assertOk();
    }

    public function test_disabled_and_revoked_sessions_lose_access_immediately(): void
    {
        $this->signInOperator();
        $user = Auth::user();
        $user->session_version = bin2hex(random_bytes(32));
        $user->save();
        $this->get('/operator')->assertRedirect('/operator/login');
        $this->signInOperator();
        Auth::user()->enabled = false;
        Auth::user()->save();
        $this->get('/operator')->assertRedirect('/operator/login');
        $this->post('/operator/login', ['email' => $user->email, 'password' => 'fixture-password-for-tests'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_invalid_credentials_are_generic_and_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/operator/login', ['email' => 'missing@example.com', 'password' => 'invalid'])
                ->assertSessionHasErrors(['email' => 'The sign-in details could not be verified.']);
        }
        $this->post('/operator/login', ['email' => 'missing@example.com', 'password' => 'invalid'])
            ->assertSessionHasErrors(['email' => 'Too many sign-in attempts. Try again in a minute.']);
        $this->assertGuest();
    }

    public function test_account_command_hashes_password_revokes_sessions_and_protects_last_admin(): void
    {
        config(['hashing.bcrypt.rounds' => 4]);
        $this->artisan('migrator:operator', ['email' => 'admin@example.com', '--role' => 'admin'])
            ->expectsQuestion('New password (at least 15 characters)', 'a-long-test-password')
            ->expectsQuestion('Confirm password', 'a-long-test-password')->assertSuccessful();
        $user = Operator::firstOrFail();
        $this->assertTrue(Hash::check('a-long-test-password', $user->password));
        $version = $user->session_version;
        $this->artisan('migrator:operator', ['email' => $user->email, '--disable' => true])->assertFailed();
        $this->artisan('migrator:operator', ['email' => $user->email, '--role' => 'operator'])->assertFailed();
        $this->artisan('migrator:operator', ['email' => $user->email, '--password' => true])
            ->expectsQuestion('New password (at least 15 characters)', 'a-new-long-password')
            ->expectsQuestion('Confirm password', 'a-new-long-password')->assertSuccessful();
        $this->assertNotSame($version, $user->fresh()->session_version);
    }

    public function test_loopback_https_proxy_keeps_login_redirects_on_https(): void
    {
        $this->signInOperator();
        $user = Auth::user();
        $this->guestOperator();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $headers = ['X-Forwarded-Proto' => 'https'];
        $this->get('/operator', $headers)->assertRedirect('https://localhost/operator/login');
        $this->post('/operator/login', ['email' => $user->email, 'password' => 'fixture-password-for-tests'], $headers)
            ->assertRedirect('https://localhost/operator');
        // Reload identity from the session, as a separate web request does.
        $this->app['auth']->forgetGuards();
        $this->get('/operator', $headers)->assertOk();
        $this->post('/operator/logout', [], $headers)->assertRedirect('https://localhost/operator/login');
    }

    public function test_external_clients_cannot_spoof_the_forwarded_scheme(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
        $this->get('/operator', ['X-Forwarded-Proto' => 'https'])->assertRedirect('http://localhost/operator/login');
    }

    public function test_only_configured_proxies_can_forward_the_client_address_and_scheme(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1', '::1', '192.0.2.10']]);
        \Illuminate\Support\Facades\Route::get('/proxy-fixture', fn (\Illuminate\Http\Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
        ]);
        $headers = [
            'X-Forwarded-For' => '198.51.100.25',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'unexpected.example',
        ];

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->get('http://localhost/proxy-fixture', $headers)
            ->assertExactJson(['ip' => '198.51.100.25', 'secure' => true, 'host' => 'localhost']);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
            ->get('http://localhost/proxy-fixture', $headers)
            ->assertExactJson(['ip' => '192.0.2.11', 'secure' => false, 'host' => 'localhost']);
    }

    public function test_login_upgrades_an_http_destination_from_an_existing_session(): void
    {
        $this->signInOperator();
        $user = Auth::user();
        $this->guestOperator();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withSession(['url.intended' => 'http://localhost/operator/settings/users'])
            ->post('/operator/login', ['email' => $user->email, 'password' => 'fixture-password-for-tests'], ['X-Forwarded-Proto' => 'https'])
            ->assertRedirect('https://localhost/operator/settings/users');
    }

}
