<?php

namespace App\Http;

use App\Support\MicrosoftOAuth;
use App\Support\OAuthSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Http;

final class MicrosoftConsentController extends OAuthConsentController
{
    protected const PROVIDER = 'microsoft';
    protected const LABEL = 'Microsoft 365';
    protected const CALLBACK = 'microsoft.callback';

    public static function enabled(): bool
    {
        return parse_url(config('app.url'), PHP_URL_SCHEME) === 'https' && MicrosoftOAuth::configured();
    }

    protected function authorizationRedirect(string $state, string $verifier): RedirectResponse
    {
        $settings = OAuthSettings::get('microsoft');
        return new RedirectResponse(MicrosoftOAuth::endpoint('authorize', $settings).'?'.http_build_query([
            'client_id' => $settings['client_id'],
            'redirect_uri' => $this->callbackUrl(),
            'response_type' => 'code',
            'scope' => MicrosoftOAuth::SCOPE.' openid profile offline_access',
            'state' => $state,
            'nonce' => hash('sha256', $verifier),
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], encoding_type: PHP_QUERY_RFC3986), 303);
    }

    protected function verifiedToken(string $code, string $verifier, bool $operator = false): ?array
    {
        $settings = OAuthSettings::get('microsoft');
        $response = Http::asForm()->timeout(12)->withoutRedirecting()->post(MicrosoftOAuth::endpoint('token', $settings), [
            'client_id' => $settings['client_id'],
            'client_secret' => $settings['client_secret'],
            'redirect_uri' => $this->callbackUrl(),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'scope' => MicrosoftOAuth::SCOPE.' openid profile offline_access',
        ]);

        if (! $response->successful()) {
            return null;
        }
        $token = $response->json();
        $email = MicrosoftOAuth::identity($token['id_token'] ?? null, hash('sha256', $verifier), $settings);
        if ($email === null || ! MicrosoftOAuth::hasMailScope($token['scope'] ?? null)
            || ! is_string($token['access_token'] ?? null) || ! preg_match('/^\S+$/D', $token['access_token'])
            || ! is_int($token['expires_in'] ?? null) || $token['expires_in'] <= 60
            || (! $operator && ! isset($token['refresh_token']))
            || (isset($token['refresh_token']) && (! is_string($token['refresh_token']) || ! preg_match('/^\S+$/D', $token['refresh_token'])))) {
            return null;
        }
        return ['email' => $email] + array_intersect_key($token, array_flip(['access_token', 'expires_in', 'refresh_token']));
    }
}
