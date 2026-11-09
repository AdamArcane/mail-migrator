<?php

namespace App\Http;

use App\Support\GenericImapFolders;
use App\Support\ImapEndpoint;
use App\Support\SourceConnection;
use App\Support\SourceConnectionDiagnostic;
use App\Support\SourceProviderInstructions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ImapSourceController
{
    public static function enabled(): bool { return parse_url(config('app.url'), PHP_URL_SCHEME) === 'https'; }

    private function eligible(string $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)->where('start_policy', 'manual')->whereNull('archived_at')
            ->whereIn('status', ['awaiting_authorization', 'awaiting_start', 'test_requested', 'preflight_requested', 'preflight_ready', 'preflight_failed', 'test_failed'])
            ->where('expires_at', '>', now());
    }

    private function authorize(Request $request, string $id): void
    {
        abort_unless(self::enabled() && $request->session()->get('migration_id') === $id, 404);
    }

    public function start(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request, $id);
        $scope = SourceConnection::retryScope($id);
        abort_if($scope !== null && ($scope['source_provider'] ?? 'google') !== 'imap', 409, 'Resume the original source provider.');
        $provider = $request->input('provider');
        $profileId = is_string($provider) && str_starts_with($provider, 'imap-') ? substr($provider, 5) : null;
        $endpoint = [];
        if ($scope !== null) {
            abort_if($profileId !== null && $profileId !== ($scope['source_profile_id'] ?? null), 409, 'Resume the original source provider.');
            $profileId = $scope['source_profile_id'] ?? null;
        } elseif ($profileId !== null) {
            $profile = DB::table('imap_source_profiles')->where('id', $profileId)->where('enabled', true)->first();
            abort_if($profile === null, 404, 'This provider is no longer available.');
            $endpoint = ['imap_host' => $profile->host, 'imap_port' => ImapEndpoint::port($profile->security), 'imap_security' => $profile->security, 'imap_login' => null];
        }

        $nonce = bin2hex(random_bytes(32));
        $changed = $this->eligible($id)->update(array_replace(SourceConnection::clear(), $endpoint, [
            'source_provider' => 'imap', 'imap_profile_id' => $profileId, 'status' => 'awaiting_authorization', 'imap_state_hash' => hash('sha256', $nonce),
            'google_authorized_email' => null, 'expected_source_email' => $scope['source'] ?? null,
            'google_connection_id' => null, 'google_state_hash' => null,
            'test_job_scope' => null, 'approved_preflight_id' => null, 'source_folders' => null,
            'destination_password' => null, 'authorized_at' => null, 'queued_at' => null, 'updated_at' => now(),
        ]));
        abort_unless($changed === 1, 409, 'The migration has already started or the invitation expired.');
        $request->session()->forget('google_flow');
        $request->session()->forget('google_errors.'.$id);
        $request->session()->put('imap_flow', ['id' => $id, 'nonce' => $nonce, 'expires' => now()->addMinutes(10)->timestamp]);
        return new RedirectResponse(route('imap.form', ['id' => $id], false), 303);
    }

    public function form(Request $request, string $id): Response
    {
        $this->authorize($request, $id);
        $flow = $request->session()->get('imap_flow');
        abort_unless(is_array($flow) && ($flow['id'] ?? null) === $id && ($flow['expires'] ?? 0) > now()->timestamp, 419);
        $job = $this->currentForm($id, $flow['nonce']);
        $profileName = $job->imap_profile_id === null ? null
            : DB::table('imap_source_profiles')->where('id', $job->imap_profile_id)->value('name');
        return response()->view('imap-source', ['id' => $id, 'connection' => $job, 'profileName' => $profileName,
            'providerInstructions' => SourceProviderInstructions::get($job->imap_profile_id ? 'imap-'.$job->imap_profile_id : 'imap'),
            'retryScope' => SourceConnection::retryScope($id), 'nonce' => $flow['nonce']], headers: ['Cache-Control' => 'no-store']);
    }

    public function save(Request $request, string $id, GenericImapFolders $imap): RedirectResponse
    {
        $this->authorize($request, $id);
        $flow = $request->session()->get('imap_flow');
        abort_unless(is_array($flow) && ($flow['id'] ?? null) === $id && ($flow['expires'] ?? 0) > now()->timestamp
            && is_string($request->input('connection_nonce')) && hash_equals($flow['nonce'], $request->input('connection_nonce')), 419);
        $limit = 'imap-connect:'.$id;
        abort_if(RateLimiter::tooManyAttempts($limit, 6), 429, 'Please wait one minute before checking the connection again.');
        RateLimiter::hit($limit, 60);
        $scope = SourceConnection::retryScope($id);
        abort_if($scope !== null && ($scope['source_provider'] ?? 'google') !== 'imap', 409, 'Resume the original source provider.');
        if ($scope !== null) {
            // A retry may update its password, never its original mailbox endpoint.
            $request->merge(['source_host' => $scope['source_host'], 'source_port' => $scope['source_port'],
                'source_security' => $scope['source_security'], 'source_login' => $scope['source']]);
        }
        $job = $this->currentForm($id, $flow['nonce']);
        if ($scope === null && $job->imap_profile_id !== null) {
            $request->merge(['source_host' => $job->imap_host, 'source_port' => $job->imap_port, 'source_security' => $job->imap_security]);
        }
        $input = $request->validate([
            'source_host' => ['required', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i'],
            'source_port' => ['required', 'integer', Rule::in([993, 143])],
            'source_security' => ['required', Rule::in(['tls', 'starttls'])],
            'source_login' => ['required', 'string', 'max:254', 'regex:/\A[A-Za-z0-9][\x21-\x7e]*\z/'],
            'source_password' => ['required', 'string', 'max:1024', 'regex:/\A[^\x00-\x1f\x7f]+\z/'],
        ]);
        $host = strtolower($input['source_host']);
        $port = (int) $input['source_port'];
        if (! ImapEndpoint::valid($host, $port, $input['source_security'], $input['source_login'])) {
            throw ValidationException::withMessages(['source_port' => 'Use port 993 with TLS or port 143 with STARTTLS.']);
        }
        $claim = bin2hex(random_bytes(32));
        $changed = $this->eligible($id)->where('source_provider', 'imap')->where('status', 'awaiting_authorization')
            ->where('imap_state_hash', hash('sha256', $flow['nonce']))->update(['imap_state_hash' => $claim]);
        abort_unless($changed === 1, 409, 'This connection form has already been used or replaced.');
        try {
            $folders = $imap->discover($host, $input['source_login'], $input['source_password'], $port, $input['source_security']);
        } catch (\RuntimeException $error) {
            $nonce = bin2hex(random_bytes(32));
            $changed = $this->eligible($id)->where('source_provider', 'imap')->where('status', 'awaiting_authorization')
                ->where('imap_state_hash', $claim)->update(['imap_state_hash' => hash('sha256', $nonce)]);
            abort_unless($changed === 1, 409, 'The connection changed. Reopen the invitation.');
            SourceConnectionDiagnostic::record($id, $job->imap_profile_id, $host, $port,
                $input['source_security'], 'failed', SourceConnectionDiagnostic::reason($error));
            $request->session()->put('imap_flow', ['id' => $id, 'nonce' => $nonce, 'expires' => now()->addMinutes(10)->timestamp]);
            throw ValidationException::withMessages(['source_connection' => 'Could not connect securely to this mailbox. Check the server, connection type, username and password. Your provider may require an app password.']);
        }
        $changed = $this->eligible($id)->where('source_provider', 'imap')->where('status', 'awaiting_authorization')
            ->where('imap_state_hash', $claim)->update([
                'imap_host' => $host, 'imap_port' => $port, 'imap_security' => $input['source_security'], 'imap_login' => $input['source_login'],
                'imap_password' => Crypt::encryptString($input['source_password']), 'imap_state_hash' => null,
                'google_authorized_email' => $input['source_login'], 'expected_source_email' => $input['source_login'],
                'google_connection_id' => (string) Str::uuid(), 'status' => 'awaiting_start', 'authorized_at' => now(),
                'source_folders' => json_encode(['mailboxes' => $folders], JSON_THROW_ON_ERROR), 'updated_at' => now(),
            ]);
        abort_unless($changed === 1, 409, 'The connection changed. Reopen the invitation.');
        SourceConnectionDiagnostic::record($id, $job->imap_profile_id, $host, $port, $input['source_security'], 'connected');
        $request->session()->forget('imap_flow');
        return new RedirectResponse(route('migration.status', ['id' => $id], false), 303);
    }

    private function currentForm(string $id, string $nonce): object
    {
        $job = $this->eligible($id)->where('source_provider', 'imap')->where('status', 'awaiting_authorization')
            ->where('imap_state_hash', hash('sha256', $nonce))
            ->first(['imap_host', 'imap_port', 'imap_security', 'imap_login', 'imap_profile_id']);
        abort_if($job === null, 409, 'This connection form is no longer current. Reopen the invitation.');
        return $job;
    }
}
