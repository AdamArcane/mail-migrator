<?php

namespace App\Http;

use App\Support\SourceMailbox;
use Illuminate\Support\Str;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class GoogleConsentController
{
    private const MAIL_SCOPE = 'https://mail.google.com/';

    public static function enabled(): bool
    {
        return parse_url(config('app.url'), PHP_URL_SCHEME) === 'https'
            && is_string(config('google-oauth.client_id'))
            && str_ends_with(config('google-oauth.client_id'), '.apps.googleusercontent.com')
            && filled(config('google-oauth.client_secret'));
    }

    public function start(Request $request, string $id): RedirectResponse
    {
        abort_unless(self::enabled() && $request->session()->get('migration_id') === $id, 404);
        $job = $this->eligible($id)->first(['id']);
        abort_if($job === null, 404);
        $retryScope = \App\Support\SourceConnection::retryScope($id);
        abort_if(($retryScope['source_provider'] ?? 'google') !== 'google', 409, 'Resume the original source provider.');
        $retrySource = SourceMailbox::retrySource($id);
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        // Race the worker claim atomically. A reconnect withdraws any queued
        // approval and invalidates the old token before opening Google.
        $updated = $this->eligible($id)->update([
            'google_state_hash' => hash('sha256', $state),
            'source_provider' => 'google', 'imap_host' => null, 'imap_port' => null, 'imap_security' => null,
            'imap_login' => null, 'imap_password' => null, 'imap_state_hash' => null,
            'status' => 'awaiting_authorization', 'queued_at' => null, 'authorized_at' => null,
            'google_authorized_email' => null, 'expected_source_email' => $retrySource, 'google_token' => null,
            'google_connection_id' => null, 'google_refresh_token' => null,
            'google_refresh_token_expires_at' => null, 'google_refresh_claim' => null,
            'google_refresh_claim_expires_at' => null,
            'test_job_scope' => null, 'approved_preflight_id' => null,
            'google_token_expires_at' => null, 'source_folders' => null,
            'destination_password' => null, 'updated_at' => now(),
        ]);
        abort_unless($updated === 1, 404);
        $request->session()->forget('google_errors.'.$id);
        $request->session()->put('google_flow', [
            'id' => $id,
            'state' => $state,
            'verifier' => $verifier,
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return new RedirectResponse('https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('google-oauth.client_id'),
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

    public function callback(Request $request): RedirectResponse
    {
        $flow = $request->session()->get('google_flow');
        $state = $request->query('state');

        abort_unless(self::enabled()
            && is_array($flow)
            && isset($flow['id'], $flow['state'], $flow['verifier'], $flow['expires'])
            && $request->session()->get('migration_id') === $flow['id']
            && now()->timestamp < $flow['expires']
            && is_string($state)
            && hash_equals($flow['state'], $state), 404);

        $id = $flow['id'];
        $exchange = hash('sha256', random_bytes(32));
        $consumed = $this->eligible($id)->where('google_state_hash', hash('sha256', $state))
            ->update(['google_state_hash' => $exchange]);
        abort_unless($consumed === 1, 404);
        $request->session()->forget('google_flow');
        $redirect = new RedirectResponse(route('migration.status', ['id' => $id], false), 303);

        $code = $request->query('code');
        if ($request->query->has('error') || ! is_string($code) || $code === '') {
            $request->session()->put('google_errors.'.$id, 'Google connection was not completed. No migration was started. Try again when you are ready.');

            return $redirect;
        }

        try {
            $token = $this->verifiedToken($code, $flow['verifier']);
        } catch (ConnectionException) {
            $token = null;
        }

        if ($token === null) {
            $request->session()->put('google_errors.'.$id, 'We could not connect to Google. Try again and allow mail access so we can copy your selected folders.');

            return $redirect;
        }

        $retryScope = \App\Support\SourceConnection::retryScope($id);
        abort_if(($retryScope['source_provider'] ?? 'google') !== 'google', 409, 'Resume the original source provider.');
        $retrySource = SourceMailbox::retrySource($id);
        if ($retrySource !== null && ! SourceMailbox::matches($retrySource, $token['email'])) {
            $request->session()->put('google_errors.'.$id, 'That Google account was not connected. To resume this migration, sign in with '.$retrySource.'. No messages were transferred from the selected account.');
            return $redirect;
        }

        $now = now();
        $this->eligible($id)->where('google_state_hash', $exchange)->update([
            'google_state_hash' => null,
            'status' => 'awaiting_start',
            'queued_at' => null,
            'destination_password' => null,
            'authorized_at' => $now,
            'google_authorized_email' => $token['email'],
            'google_connection_id' => (string) Str::uuid(),
            'google_refresh_token' => isset($token['refresh_token']) ? Crypt::encryptString($token['refresh_token']) : null,
            'google_refresh_token_expires_at' => isset($token['refresh_token_expires_in']) ? $now->copy()->addSeconds($token['refresh_token_expires_in']) : null,
            // Connection snapshot for operator review and subsequent worker claims.
            'expected_source_email' => $token['email'],
            'test_job_scope' => null, 'approved_preflight_id' => null,
            'google_token' => Crypt::encryptString($token['access_token']),
            'source_folders' => null,
            'google_token_expires_at' => $now->copy()->addSeconds(min($token['expires_in'], 3600) - 30),
            'updated_at' => $now,
        ]);

        $request->session()->forget('google_errors.'.$id);
        return $redirect;
    }

    private function verifiedToken(string $code, string $verifier): ?array
    {
        $tokenResponse = Http::asForm()->timeout(12)->withoutRedirecting()->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('google-oauth.client_id'),
            'client_secret' => config('google-oauth.client_secret'),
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

    private function callbackUrl(): string
    {
        return rtrim(config('app.url'), '/').route('google.callback', absolute: false);
    }

    private function eligible(string $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')
            ->whereIn('status', ['awaiting_authorization', 'awaiting_start', 'test_requested', 'preflight_requested', 'preflight_ready', 'preflight_failed', 'test_failed'])
            ->where('expires_at', '>', now());
    }
}
