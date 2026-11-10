<?php

namespace App\Http;

use App\Support\CustomOAuthSource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;

final class CustomOAuthConsentController extends OAuthConsentController
{
    public function __construct(private readonly object $profile) {}

    public static function enabled(): bool
    {
        return parse_url(config('app.url'), PHP_URL_SCHEME) === 'https' && extension_loaded('curl');
    }

    public function start(Request $request, string $id): RedirectResponse
    {
        $redirect = parent::start($request, $id);
        $request->session()->put('custom_oauth_continue', [
            'provider' => $this->provider(), 'url' => $redirect->getTargetUrl(),
        ]);

        // Keep the invitation POST and its redirects within the form-action policy.
        return new RedirectResponse(route('custom-oauth.continue', ['id' => $id], false), 303);
    }

    public static function continuation(Request $request, string $id): Response
    {
        $continuation = $request->session()->get('custom_oauth_continue');
        abort_unless(is_array($continuation) && $request->session()->get('migration_id') === $id, 404);
        $flow = $request->session()->get($continuation['provider'].'_flow');
        $profile = CustomOAuthSource::find($continuation['provider']);
        abort_unless($profile !== null && ($flow['id'] ?? null) === $id && ($flow['expires'] ?? 0) > now()->timestamp, 404);
        $controller = new self($profile);
        abort_unless($controller->eligible($id)->where('source_provider', $continuation['provider'])
            ->where('google_state_hash', hash('sha256', $flow['state']))->exists(), 404);
        return response()->view('custom-oauth-continue', ['label' => $profile->name, 'url' => $continuation['url'], 'id' => $id],
            headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    protected function provider(): string
    {
        return CustomOAuthSource::PREFIX.$this->profile->id;
    }

    protected function label(): string
    {
        return $this->profile->name;
    }

    protected function callbackUrl(): string
    {
        return CustomOAuthSource::callbackUrl($this->profile);
    }

    protected function authorizationRedirect(string $state, string $verifier): RedirectResponse
    {
        $scopes = array_unique(array_merge(['openid', 'email'], explode(' ', $this->profile->scopes)));
        return new RedirectResponse($this->profile->authorize_url.'?'.http_build_query([
            'client_id' => $this->profile->client_id,
            'redirect_uri' => $this->callbackUrl(),
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'state' => $state,
            'nonce' => hash('sha256', $verifier),
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], encoding_type: PHP_QUERY_RFC3986), 303);
    }

    protected function verifiedToken(string $code, string $verifier, bool $operator = false): ?array
    {
        try {
            $response = CustomOAuthSource::request($this->profile->token_url)->asForm()->post($this->profile->token_url, [
                'client_id' => $this->profile->client_id,
                'client_secret' => Crypt::decryptString($this->profile->client_secret),
                'redirect_uri' => $this->callbackUrl(),
                'grant_type' => 'authorization_code',
                'code' => $code,
                'code_verifier' => $verifier,
            ]);
            if (! $response->successful()) {
                return null;
            }
            $token = $response->json();
            if (! CustomOAuthSource::validAccessToken($token['access_token'] ?? null)
                || ! is_int($token['expires_in'] ?? null) || $token['expires_in'] <= 60
                || (isset($token['refresh_token']) && (! is_string($token['refresh_token']) || ! preg_match('/^\S+$/D', $token['refresh_token'])))
                || (isset($token['refresh_token_expires_in']) && (! is_int($token['refresh_token_expires_in']) || $token['refresh_token_expires_in'] <= 0))) {
                return null;
            }
            $identity = CustomOAuthSource::identity($this->profile, $token['access_token']);
            if ($identity === null || ! CustomOAuthSource::validIdToken($this->profile, $token['id_token'] ?? null, hash('sha256', $verifier), $identity['subject'])) {
                return null;
            }
            return $identity + array_intersect_key($token, array_flip(['access_token', 'expires_in', 'refresh_token', 'refresh_token_expires_in']));
        } catch (\RuntimeException) {
            return null;
        }
    }
}
