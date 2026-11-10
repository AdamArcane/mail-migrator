<?php

namespace App\Http;

use App\Support\SourceMailbox;
use App\Support\GoogleCredentials;
use App\Support\MailboxConnection;
use Illuminate\Support\Str;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

abstract class OAuthConsentController
{
    abstract public static function enabled(): bool;

    abstract protected function authorizationRedirect(string $state, string $verifier): RedirectResponse;

    abstract protected function verifiedToken(string $code, string $verifier, bool $operator = false): ?array;

    public function start(Request $request, string $id): RedirectResponse
    {
        abort_unless(static::enabled() && $request->session()->get('migration_id') === $id, 404);
        $job = $this->eligible($id)->first(['id']);
        abort_if($job === null, 404);
        $retryScope = \App\Support\SourceConnection::retryScope($id);
        abort_if($retryScope !== null && ($retryScope['source_provider'] ?? 'google') !== $this->provider(), 409, 'Resume the original source provider.');
        $retrySource = SourceMailbox::retrySource($id);
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        // Race the worker claim atomically. A reconnect withdraws any queued
        // approval and invalidates the old token before opening the provider.
        $updated = $this->eligible($id)->update([
            'google_state_hash' => hash('sha256', $state),
            'source_provider' => $this->provider(), 'oauth_subject' => null, 'imap_host' => null, 'imap_port' => null, 'imap_security' => null,
            'imap_login' => null, 'imap_profile_id' => null, 'imap_password' => null, 'imap_state_hash' => null,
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
        $request->session()->put($this->provider().'_flow', [
            'id' => $id,
            'state' => $state,
            'verifier' => $verifier,
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return $this->authorizationRedirect($state, $verifier);
    }

    public function startOperator(Request $request, string $flow): RedirectResponse
    {
        abort_unless(static::enabled(), 404);
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $redirect = $this->authorizationRedirect($state, $verifier);
        $request->session()->forget('operator_mailboxes.'.$flow.'.pending');
        $request->session()->put('operator_mailboxes.'.$flow.'.oauth', [
            'provider' => $this->provider(), 'state' => $state, 'verifier' => $verifier, 'url' => $redirect->getTargetUrl(),
        ]);

        return OperatorMailboxController::redirectToFlow($flow);
    }

    private function operatorCallback(Request $request, string $flow, array $oauth): RedirectResponse
    {
        abort_unless(static::enabled(), 404);
        OperatorMailboxController::context($request, $flow);
        $request->session()->forget('operator_mailboxes.'.$flow.'.oauth');
        $code = $request->query('code');
        try {
            $token = ! $request->query->has('error') && is_string($code) && $code !== ''
                ? $this->verifiedToken($code, $oauth['verifier'], operator: true) : null;
        } catch (ConnectionException) {
            $token = null;
        }
        $host = MailboxConnection::oauthHost($this->provider());
        if ($token === null || $host === null) {
            $request->session()->flash('operator_mailbox_error', 'Could not connect to '.$this->label().'. Try again and allow mail access.');
        } else {
            $mailbox = MailboxConnection::create(GoogleCredentials::rotated($token) + [
                'provider' => $this->provider(), 'host' => $host, 'login' => $token['email'],
                'security' => 'tls', 'subject' => $token['subject'] ?? null,
            ]);
            $request->session()->put('operator_mailboxes.'.$flow.'.pending', $mailbox->id);
        }

        return OperatorMailboxController::redirectToFlow($flow);
    }

    public function callback(Request $request): RedirectResponse
    {
        $flow = $request->session()->get($this->provider().'_flow');
        $state = $request->query('state');

        foreach ($request->session()->get('operator_mailboxes', []) as $id => $context) {
            $oauth = $context['oauth'] ?? null;
            if (is_string($state) && $oauth !== null && $context['expires'] > now()->timestamp
                && $oauth['provider'] === $this->provider() && hash_equals($oauth['state'], $state)) {
                return app(OperatorSession::class)->handle($request, fn () => $this->operatorCallback($request, $id, $oauth));
            }
        }

        abort_unless(static::enabled()
            && is_array($flow)
            && isset($flow['id'], $flow['state'], $flow['verifier'], $flow['expires'])
            && $request->session()->get('migration_id') === $flow['id']
            && now()->timestamp < $flow['expires']
            && is_string($state)
            && hash_equals($flow['state'], $state), 404);

        $id = $flow['id'];
        $exchange = hash('sha256', random_bytes(32));
        $consumed = $this->eligible($id)->where('source_provider', $this->provider())->where('google_state_hash', hash('sha256', $state))
            ->update(['google_state_hash' => $exchange]);
        abort_unless($consumed === 1, 404);
        $request->session()->forget($this->provider().'_flow');
        $redirect = new RedirectResponse(route('migration.status', ['id' => $id], false), 303);

        $code = $request->query('code');
        if ($request->query->has('error') || ! is_string($code) || $code === '') {
            $request->session()->put('google_errors.'.$id, $this->label().' connection was not completed. No migration was started. Try again when you are ready.');

            return $redirect;
        }

        try {
            $token = $this->verifiedToken($code, $flow['verifier']);
        } catch (ConnectionException) {
            $token = null;
        }

        if ($token === null) {
            $request->session()->put('google_errors.'.$id, 'We could not connect to '.$this->label().'. Try again and allow mail access so we can copy your selected folders.');

            return $redirect;
        }

        $retryScope = \App\Support\SourceConnection::retryScope($id);
        abort_if($retryScope !== null && ($retryScope['source_provider'] ?? 'google') !== $this->provider(), 409, 'Resume the original source provider.');
        $retrySource = SourceMailbox::retrySource($id);
        if ($retrySource !== null && (! SourceMailbox::matches($retrySource, $token['email'])
            || ($retryScope['source_subject'] ?? null) !== ($token['subject'] ?? null))) {
            $request->session()->put('google_errors.'.$id, 'That '.$this->label().' account was not connected. To resume this migration, sign in with '.$retrySource.'. No messages were transferred from the selected account.');
            return $redirect;
        }

        $now = now();
        $this->eligible($id)->where('source_provider', $this->provider())->where('google_state_hash', $exchange)->update([
            'google_state_hash' => null,
            'status' => 'awaiting_start',
            'queued_at' => null,
            'destination_password' => null,
            'authorized_at' => $now,
            'google_authorized_email' => $token['email'],
            'oauth_subject' => $token['subject'] ?? null,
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

    protected function provider(): string
    {
        return static::PROVIDER;
    }

    protected function label(): string
    {
        return static::LABEL;
    }

    protected function callbackUrl(): string
    {
        return rtrim(config('app.url'), '/').route(static::CALLBACK, absolute: false);
    }

    protected function eligible(string $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('migration_requests')->where('id', $id)->whereNull('archived_at')
            ->where('google_oauth', true)->where('start_policy', 'manual')
            ->whereIn('status', ['awaiting_authorization', 'awaiting_start', 'test_requested', 'preflight_requested', 'preflight_ready', 'preflight_failed', 'test_failed'])
            ->where('expires_at', '>', now());
    }
}
