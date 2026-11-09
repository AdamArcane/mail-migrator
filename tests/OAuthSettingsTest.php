<?php

namespace Tests;

use App\Support\OAuthSettings;
use App\Support\TestInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class OAuthSettingsTest extends TestCase
{
    use RefreshDatabase, SignsInOperators;

    private const GOOGLE = ['client_id' => 'saved.apps.googleusercontent.com', 'oauth_client_secret' => 'stored-google-secret'];
    private const MICROSOFT = [
        'client_id' => '12345678-1234-4234-8234-123456789abc',
        'tenant_id' => '87654321-1234-4234-8234-123456789abc',
        'oauth_client_secret' => 'stored-microsoft-secret',
    ];

    public function test_oauth_settings_are_admin_only(): void
    {
        $this->get('/operator/settings/oauth')->assertRedirect('/operator/login');
        $this->signInOperator('operator');
        $this->get('/operator/settings/oauth')->assertForbidden();
        $this->get('/operator/settings/source-providers/oauth/google/edit')->assertForbidden();
        $this->post('/operator/settings/oauth/google', self::GOOGLE)->assertForbidden();
        $this->assertDatabaseCount('oauth_settings', 0);
    }

    public function test_saved_credentials_override_environment_and_are_used_for_consent_without_displaying_secrets(): void
    {
        config(['app.url' => 'https://localhost', 'google-oauth.client_id' => 'env.apps.googleusercontent.com', 'google-oauth.client_secret' => 'env-secret']);
        $this->assertSame('env-secret', OAuthSettings::get('google')['client_secret']);
        $this->signInOperator();
        $this->get('/operator/settings/source-providers/oauth/google/edit')->assertOk()->assertSee('Using server environment settings.')->assertDontSee('env-secret');
        foreach (['google' => self::GOOGLE, 'microsoft' => self::MICROSOFT] as $provider => $settings) {
            $path = '/operator/settings/oauth/'.$provider;
            $this->post($path, $settings)->assertStatus(303);
            $encrypted = DB::table('oauth_settings')->where('provider', $provider)->value('client_secret');
            $this->assertNotSame($settings['oauth_client_secret'], $encrypted);
            $this->assertSame($settings['oauth_client_secret'], Crypt::decryptString($encrypted));
            $this->post($path, array_replace($settings, ['oauth_client_secret' => '']))->assertStatus(303);
            $this->assertSame($encrypted, DB::table('oauth_settings')->where('provider', $provider)->value('client_secret'));
            $this->get('/operator/settings/source-providers/oauth/'.$provider.'/edit')->assertOk()->assertSee('/oauth/'.$provider.'/callback')
                ->assertDontSee($settings['oauth_client_secret'])->assertDontSee($encrypted);
            $invite = TestInvitation::issue('manual', true);
            $this->get('/invite/'.$invite['token'])->assertStatus(303);
            $response = $this->post('/migration/'.$invite['id'].'/authorize', ['provider' => $provider])->assertStatus(303);
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
            $this->assertSame($settings['client_id'], $query['client_id']);
            $this->assertArrayNotHasKey('client_secret', $query);
            $this->signInOperator();
        }
    }

    public function test_validation_preserves_credentials_and_never_flashes_secrets(): void
    {
        $this->signInOperator();
        $path = '/operator/settings/oauth/google';
        $this->post($path, self::GOOGLE)->assertStatus(303);
        $this->post($path, ['client_id' => 'other.apps.googleusercontent.com'])->assertSessionHasErrors('oauth_client_secret', null, 'google');
        $this->post($path, ['client_id' => 'invalid', 'oauth_client_secret' => 'do-not-flash'])->assertSessionHasErrors('client_id', null, 'google');
        $this->assertArrayNotHasKey('oauth_client_secret', session()->getOldInput());
        $this->assertSame(self::GOOGLE['client_id'], OAuthSettings::get('google')['client_id']);
        $invite = TestInvitation::issue('manual', true);
        DB::table('migration_requests')->where('id', $invite['id'])->update(['status' => 'test_running']);
        $this->post($path, array_replace(self::GOOGLE, ['oauth_client_secret' => 'replacement-secret']))
            ->assertSessionHasErrors('client_id', null, 'google');
        $this->assertSame(self::GOOGLE['oauth_client_secret'], OAuthSettings::get('google')['client_secret']);
    }
}
