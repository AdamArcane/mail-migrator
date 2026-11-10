<?php

namespace App\Http;

use App\Support\SourceMailbox;
use App\Support\OAuthSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Http;

final class GoogleConsentController extends OAuthConsentController
{
    protected const PROVIDER = 'google';
    protected const LABEL = 'Google';
    protected const CALLBACK = 'google.callback';
    private const MAIL_SCOPE = 'https://mail.google.com/';

    public static function enabled(): bool
    {
        $settings = OAuthSettings::get('google');
        return parse_url(config('app.url'), PHP_URL_SCHEME) === 'https'
            && is_string($settings['client_id'])
            && str_ends_with($settings['client_id'], '.apps.googleusercontent.com')
            && filled($settings['client_secret']);
    }

    protected function authorizationRedirect(string $state, string $verifier): RedirectResponse
    {
        $settings = OAuthSettings::get('google');
        return new RedirectResponse('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $settings['client_id'],
            'redirect_uri' => $this->callbackUrl(),
            'response_type' => 'code',
            'scope' => 'openid email '.self::MAIL_SCOPE,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'access_type' => 'offline',
            'prompt' => 'select_account consent',
        ], encoding_type: PHP_QUERY_RFC3986), 303);
    }

    protected function verifiedToken(string $code, string $verifier, bool $operator = false): ?array
    {
        $settings = OAuthSettings::get('google');
        $tokenResponse = Http::asForm()->timeout(12)->withoutRedirecting()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $settings['client_id'],
            'client_secret' => $settings['client_secret'],
            'redirect_uri' => $this->callbackUrl(),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
        ]);

        if (! $tokenResponse->successful()) {
            return null;
        }

        $token = $tokenResponse->json();
        if (! is_string($token['access_token'] ?? null)
            || ! preg_match('/^\S+$/D', $token['access_token'])
            || ! is_int($token['expires_in'] ?? null)
            || $token['expires_in'] <= 60
            || ! is_string($token['scope'] ?? null)
            || ! in_array(self::MAIL_SCOPE, explode(' ', $token['scope']), true)
            || (isset($token['refresh_token']) && (! is_string($token['refresh_token']) || ! preg_match('/^\S+$/D', $token['refresh_token'])))
            || (isset($token['refresh_token_expires_in']) && (! is_int($token['refresh_token_expires_in']) || $token['refresh_token_expires_in'] <= 0))) {
            return null;
        }

        $identity = Http::withToken($token['access_token'])->timeout(12)->withoutRedirecting()
            ->get('https://openidconnect.googleapis.com/v1/userinfo');
        $email = $identity->json('email');

        return $identity->successful() && $identity->json('email_verified') === true
            && is_string($email) && SourceMailbox::valid($email)
            ? ['email' => SourceMailbox::normalize($email), 'access_token' => $token['access_token'], 'expires_in' => $token['expires_in']]
                + array_intersect_key($token, array_flip(['refresh_token', 'refresh_token_expires_in']))
            : null;
    }
}
