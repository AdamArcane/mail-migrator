<?php

namespace App\Http;

use App\Support\CustomOAuthSource;
use App\Support\GenericImapFolders;
use App\Support\GoogleCredentials;
use App\Support\ImapEndpoint;
use App\Support\MailboxConnection;
use App\Support\MigrationDestination;
use App\Support\MigrationRetry;
use App\Support\MigrationVerification;
use App\Support\SourceMailbox;
use App\Support\SupportedSourceProviders;
use App\Support\TestJobScope;
use App\Support\TokenRefreshFailure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OperatorMailboxController
{
    private const POLICY = "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public static function begin(Request $request, array $context): RedirectResponse
    {
        abort_unless(MailboxConnection::available(), 409, 'Shared mailboxes are unavailable until the database is updated.');
        $flow = (string) Str::uuid();
        $flows = array_filter($request->session()->get('operator_mailboxes', []), fn (array $entry) => $entry['expires'] > now()->timestamp);
        $flows[$flow] = $context + ['expires' => now()->addMinutes(15)->timestamp, 'operator' => $request->user()->id];
        $request->session()->put('operator_mailboxes', $flows);

        return new RedirectResponse(route('operator.mailbox.form', ['flow' => $flow], false), 303);
    }

    public function destination(Request $request, string $id): RedirectResponse
    {
        $job = self::destinationJob($id);
        return self::begin($request, [
            'target' => 'destination', 'migration' => $id,
            'reconnect' => $request->boolean('reconnect') || $job->status !== 'awaiting_start',
        ]);
    }

    public function reconnectSource(Request $request, string $id): RedirectResponse
    {
        $job = self::reconnectableSource($id)->first();
        abort_if($job === null, 409);

        return self::begin($request, ['target' => 'source', 'migration' => $id]);
    }

    public function saved(Request $request, ?int $id = null): RedirectResponse
    {
        $account = $id === null ? null : MailboxConnection::saved()->firstWhere('id', $id);
        abort_if($id !== null && $account === null, 404);

        return self::begin($request, ['target' => 'saved', 'saved' => $id] + ($account ? ['provider' => $account->provider] : []));
    }

    public function confirmDelete(Request $request, int $id): Response
    {
        $mailbox = MailboxConnection::saved()->firstWhere('id', $id);
        abort_if($mailbox === null, 404);

        $inModal = $request->boolean('modal');
        return response()->view($inModal ? 'operator-mailbox-action-content' : 'operator-mailbox-action', [
            'mailbox' => $mailbox, 'inModal' => $inModal,
        ], headers: ['Content-Security-Policy' => self::POLICY]);
    }

    private function saveName(Request $request, string $flow, int $id, array $name): RedirectResponse
    {
        if ($name !== []) {
            abort_unless(DB::table('saved_destinations')->where('id', $id)->update($name) === 1, 404);
        }
        return $this->savedRedirect($request, $flow);
    }

    private function savedRedirect(Request $request, string $flow): RedirectResponse
    {
        $request->session()->forget('operator_mailboxes.'.$flow);
        $request->session()->flash('operator_notice', 'Mailbox saved.');

        return new RedirectResponse(route('operator.destinations', absolute: false), 303);
    }

    public function delete(Request $request, int $id): RedirectResponse
    {
        // Migrations can still reference the connection. The existing cleanup removes unused connections.
        abort_unless(DB::table('saved_destinations')->where('id', $id)->delete() === 1, 404);
        $request->session()->flash('operator_notice', 'Saved mailbox deleted.');

        return new RedirectResponse(route('operator.destinations', absolute: false), 303);
    }

    public function form(Request $request, string $flow)
    {
        $context = self::context($request, $flow);
        $providers = SupportedSourceProviders::labels();
        $expected = self::expected($context);
        $locked = $context['provider'] ?? $expected->provider ?? null;
        $provider = $locked ?? $request->query('provider');
        $provider = is_string($provider) && isset($providers[$provider]) ? $provider : null;
        if (isset($context['saved'])) {
            $providers[$expected->provider_option] ??= $expected->label;
            $selection = $request->old('provider', $context['selected_provider'] ?? $expected->provider_option);
            $provider = is_string($selection) && isset($providers[$selection]) ? $selection : $expected->provider_option;
        }
        $account = MailboxConnection::find($context['pending'] ?? null);
        $profile = $provider !== null && str_starts_with($provider, 'imap-')
            ? DB::table('imap_source_profiles')->where('id', substr($provider, 5))->where('enabled', true)->first() : null;

        return response()->view('operator-mailbox-connect', [
            'flow' => $flow, 'context' => $context, 'providers' => $providers, 'provider' => $provider,
            'account' => $account === null ? null : (object) [
                'login' => $account->login, 'host' => $account->host, 'provider' => $account->provider,
            ],
            'profile' => $profile, 'expected' => $expected,
            'canSave' => $account !== null && GoogleCredentials::canRefresh($account),
            'canName' => self::canName($context),
            'canRename' => isset($context['saved']) && MailboxConnection::namesAvailable(),
            'returnUrl' => self::returnUrl($context),
        ], headers: ['Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'"]);
    }

    public function connect(Request $request, string $flow, GenericImapFolders $imap): RedirectResponse
    {
        $context = self::context($request, $flow);
        $expected = self::expected($context);
        $name = self::displayName($request, $context);
        $provider = $context['provider'] ?? $expected->provider ?? $request->input('provider');
        if (isset($context['saved'])) {
            $provider = $request->input('provider', $expected->provider_option);
            if ($provider === $expected->provider_option && $expected->provider !== 'imap' && ! $request->boolean('reconnect')) {
                return $this->saveName($request, $flow, $context['saved'], $name);
            }
        }
        abort_unless(is_string($provider) && isset(SupportedSourceProviders::labels()[$provider]), 409, 'This provider is unavailable.');
        if (isset($context['saved']) && ($provider === 'imap' || str_starts_with($provider, 'imap-'))) {
            $profile = $provider === 'imap' ? null : DB::table('imap_source_profiles')
                ->where('id', substr($provider, 5))->where('enabled', true)->first();
            abort_if($provider !== 'imap' && $profile === null, 409, 'This IMAP preset is unavailable.');

            return $this->updateSavedImap($request, $flow, $expected, $name, $imap, $profile);
        }
        if ($provider !== 'imap' && ! str_starts_with($provider, 'imap-')) {
            $controller = str_starts_with($provider, CustomOAuthSource::PREFIX)
                ? new CustomOAuthConsentController(CustomOAuthSource::find($provider))
                : app(SupportedSourceProviders::authorizer($provider));
            if (isset($context['saved'])) {
                $request->session()->put('operator_mailboxes.'.$flow.'.name_update', $name);
                $request->session()->put('operator_mailboxes.'.$flow.'.selected_provider', $provider);
            }
            return $controller->startOperator($request, $flow);
        }

        $profile = $provider === 'imap' ? null
            : DB::table('imap_source_profiles')->where('id', substr($provider, 5))->where('enabled', true)->first();
        abort_if($provider !== 'imap' && $profile === null, 409, 'This IMAP preset is unavailable.');
        if ($expected !== null || $profile !== null) {
            $request->merge([
                'host' => $expected->host ?? $profile->host, 'security' => $expected->security ?? $profile->security,
            ] + ($expected !== null ? ['login' => $expected->login] : []));
        }
        $input = $request->validate(MigrationDestination::rules() + [
            'security' => ['required', Rule::in(['tls', 'starttls'])],
            'save_mailbox' => ['sometimes', 'boolean'],
        ]);
        $host = strtolower($input['host']);
        $port = ImapEndpoint::port($input['security']);
        try {
            $folders = $imap->discover($host, $input['login'], $input['password'], $port, $input['security']);
        } catch (\RuntimeException) {
            throw ValidationException::withMessages(['connection' => 'Could not connect securely. Check the IMAP server, username and password.']);
        }
        $mailbox = (object) [
            'provider' => 'imap', 'host' => $host, 'login' => $input['login'], 'security' => $input['security'],
            'encrypted_password' => Crypt::encryptString($input['password']),
        ];

        return $this->finish($request, $flow, $context, $mailbox, (bool) ($input['save_mailbox'] ?? false), $folders, $name);
    }

    private function updateSavedImap(Request $request, string $flow, object $saved, array $name, GenericImapFolders $imap, ?object $profile): RedirectResponse
    {
        if ($profile !== null) {
            $request->merge(['host' => $profile->host, 'security' => $profile->security]);
        }
        $rules = MigrationDestination::rules();
        $input = $request->validate([
            'host' => $saved->provider === 'imap' ? ['sometimes', ...$rules['host']] : $rules['host'],
            'login' => ['sometimes', ...$rules['login']],
            'security' => ['sometimes', 'required', Rule::in(['tls', 'starttls'])],
            'password' => ['nullable', ...array_diff($rules['password'], ['required'])],
        ]);
        $connection = [
            'host' => strtolower($input['host'] ?? $saved->host),
            'login' => $input['login'] ?? $saved->login,
            'security' => $input['security'] ?? $saved->security,
        ];
        $original = ['host' => $saved->host, 'login' => $saved->login, 'security' => $saved->security];
        $password = $input['password'] ?? null;
        if ($profile !== null && strcasecmp($connection['host'], $saved->host) !== 0 && $password === null) {
            throw ValidationException::withMessages(['password' => 'Enter the IMAP password for the selected provider.']);
        }
        $endpointChanged = $saved->provider !== 'imap' || $connection !== (['host' => strtolower($saved->host)] + $original);
        if (! $endpointChanged && $password === null) {
            return $this->saveName($request, $flow, $saved->id, $name);
        }

        $query = DB::table('saved_destinations')->where('id', $saved->id)->where('provider', $saved->provider)
            ->where('connection_id', $saved->connection_id)->where($original);
        $encrypted = $query->value('encrypted_password');
        try {
            $storedPassword = $encrypted === null ? null : Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            $storedPassword = null;
        }
        $passwordChanged = $password !== null && ($storedPassword === null || ! hash_equals($storedPassword, $password));
        if (! $endpointChanged && ! $passwordChanged) {
            return $this->saveName($request, $flow, $saved->id, $name);
        }

        $password ??= $storedPassword;
        if ($password === null) {
            throw ValidationException::withMessages(['password' => 'Enter the IMAP password to verify this connection.']);
        }
        try {
            $imap->discover($connection['host'], $connection['login'], $password,
                ImapEndpoint::port($connection['security']), $connection['security']);
        } catch (\RuntimeException) {
            throw ValidationException::withMessages(['connection' => 'Could not connect securely. Check the IMAP server, username and password.']);
        }

        try {
            $updated = $query->where('encrypted_password', $encrypted)->update($connection + $name + [
                'provider' => 'imap', 'connection_id' => null,
                'encrypted_password' => $passwordChanged ? Crypt::encryptString($password) : $encrypted,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['connection' => 'A mailbox with these connection settings is already saved.']);
        }
        abort_unless($updated === 1, 409, 'The saved mailbox changed. Reopen it and try again.');

        return $this->savedRedirect($request, $flow);
    }

    public function confirm(Request $request, string $flow): RedirectResponse
    {
        $context = self::context($request, $flow);
        $account = MailboxConnection::find($context['pending'] ?? null);
        abort_unless(MailboxConnection::oauthUsable($account) && isset(SupportedSourceProviders::labels()[$account->provider]), 409, 'The connection expired. Connect the mailbox again.');
        $input = $request->validate(['save_mailbox' => ['sometimes', 'boolean']]);
        $name = self::displayName($request, $context) + ($context['name_update'] ?? []);

        try {
            $account = MailboxConnection::fresh($account->id);
            $folders = MailboxConnection::discoverOAuthFolders($account);
        } catch (\RuntimeException) {
            throw ValidationException::withMessages(['connection' => 'Could not verify IMAP access to this mailbox. Check the provider settings or reconnect.']);
        }
        try {
            return $this->finish($request, $flow, $context, $account, (bool) ($input['save_mailbox'] ?? false), $folders, $name);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['connection' => 'A mailbox with these connection settings is already saved.']);
        }
    }

    public function useSaved(Request $request, string $name, int $id): RedirectResponse
    {
        $account = DB::table('saved_destinations')->where('id', $id)->first();
        if ($account === null || ! isset(SupportedSourceProviders::labels()[$account->provider])) {
            throw ValidationException::withMessages(['source_mailbox' => 'This saved mailbox is unavailable. Choose a different source.']);
        }
        $folders = null;
        try {
            if ($account->provider === 'imap') {
                $folders = app(GenericImapFolders::class)->discover($account->host, $account->login,
                    Crypt::decryptString($account->encrypted_password), ImapEndpoint::port($account->security), $account->security);
            } else {
                $account = $account->connection_id === null ? null : MailboxConnection::fresh($account->connection_id);
                if ($account === null || ! GoogleCredentials::canRefresh($account)) {
                    throw new TokenRefreshFailure(true, 'Mailbox');
                }
                $folders = MailboxConnection::discoverOAuthFolders($account);
            }
        } catch (\RuntimeException) {
            throw ValidationException::withMessages(['source_mailbox' => 'Could not connect to this saved mailbox. Reconnect it from Mailboxes or choose a different source.']);
        }

        $id = DB::transaction(function () use ($name, $account, $folders): string {
            $id = self::createSource($name, $account, $folders);
            if ($account->provider !== 'imap' && MailboxConnection::find($account->id) === null) {
                throw ValidationException::withMessages(['source_mailbox' => 'This saved mailbox is unavailable. Choose a different source.']);
            }

            return $id;
        });
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public static function context(Request $request, string $flow): array
    {
        $context = $request->session()->get('operator_mailboxes.'.$flow);
        abort_unless(is_array($context) && $context['expires'] > now()->timestamp && $context['operator'] === $request->user()?->id, 404);
        return $context;
    }

    public static function redirectToFlow(string $flow): RedirectResponse
    {
        return new RedirectResponse(route('operator.mailbox.form', ['flow' => $flow], false), 303);
    }

    private function finish(Request $request, string $flow, array $context, object $account, bool $save, array $folders, array $name): RedirectResponse
    {
        $expected = self::expected($context);
        $changingProvider = isset($context['saved'], $context['selected_provider'])
            && $context['selected_provider'] !== $expected->provider && $context['selected_provider'] === $account->provider;
        if ($expected !== null && ! $changingProvider && ! self::matches($account, $expected)) {
            throw ValidationException::withMessages(['connection' => 'Connect the original mailbox to continue.']);
        }
        $id = DB::transaction(function () use ($context, $account, $save, $folders, $name): ?string {
            if ($save || $context['target'] === 'saved') {
                if ($account->provider !== 'imap' && ! GoogleCredentials::canRefresh($account)) {
                    throw ValidationException::withMessages(['connection' => 'This provider did not grant renewable access. Connect again to save this mailbox.']);
                }
                MailboxConnection::save($account, $name, $context['saved'] ?? null);
            }
            if ($context['target'] === 'destination') {
                $id = $context['migration'];
                $job = self::destinationJob($id);
                $migration = self::migration($id)->where('status', $job->status)->where('active_attempt_id', $job->active_attempt_id);
                $original = self::destinationScope($job, $context['reconnect']);
                if ($original !== null && ! MailboxConnection::matchesDestination($account, $original)) {
                    throw ValidationException::withMessages(['connection' => 'Connect the original destination mailbox to resume.']);
                }
                if ($account->provider === 'imap') {
                    $account = MailboxConnection::create((array) $account);
                }
                abort_unless($migration->where('destination_draft_id', $job->destination_draft_id)
                    ->update([
                        'destination_draft_id' => $account->id, 'destination_mailbox_id' => null,
                        'destination_password' => null, 'approved_preflight_id' => null,
                        'status' => $job->status === 'preflight_ready' ? 'awaiting_start' : $job->status,
                        'updated_at' => now(),
                    ]) === 1, 409);

                return $id;
            }
            if ($context['target'] === 'source') {
                $id = $context['migration'];
                $query = self::reconnectableSource($id);
                $job = $query->first();
                abort_if($job === null, 409);
                abort_unless($query->where('google_connection_id', $job->google_connection_id)
                    ->where('status', $job->status)->where('active_attempt_id', $job->active_attempt_id)
                    ->update(self::sourceValues($account, $folders) + GoogleCredentials::clear() + [
                        'status' => 'awaiting_start', 'approved_preflight_id' => null, 'queued_at' => null,
                        'destination_password' => null, 'destination_mailbox_id' => null, 'updated_at' => now(),
                    ]) === 1, 409);
                return $id;
            }
            return $context['target'] === 'new' ? self::createSource($context['name'], $account, $folders) : null;
        });
        $request->session()->forget('operator_mailboxes.'.$flow);
        $notice = match ($context['target']) {
            'saved' => 'Mailbox saved.',
            'source' => 'Source mailbox reconnected.',
            'destination' => 'Destination mailbox connected for this migration.',
            default => null,
        };
        if ($notice !== null) {
            $request->session()->flash('operator_notice', $notice);
        }

        return new RedirectResponse($id === null ? route('operator.destinations', absolute: false)
            : route('operator.setup', ['id' => $id], false), 303);
    }

    private static function canName(array $context): bool
    {
        return $context['target'] === 'saved' && ! isset($context['saved']) && MailboxConnection::namesAvailable();
    }

    private static function displayName(Request $request, array $context): array
    {
        if ($context['target'] !== 'saved' || ! $request->has('display_name') || ! MailboxConnection::namesAvailable()) {
            return [];
        }

        $name = $request->validate(['display_name' => ['nullable', 'string', 'max:120']]);

        return isset($context['saved']) || $name['display_name'] !== null ? $name : [];
    }

    private static function expected(array $context): ?object
    {
        if (isset($context['saved'])) {
            $account = MailboxConnection::saved()->firstWhere('id', $context['saved']);
            abort_if($account === null, 404);
            return $account;
        }
        if ($context['target'] === 'source') {
            $job = self::reconnectableSource($context['migration'])->first();
            abort_if($job === null, 409);
            $original = MigrationRetry::scope($job->id);
            $provider = $original === null ? $job->source_provider : ($original['source_provider'] ?? 'google');
            return (object) [
                'provider' => $provider,
                'host' => $original === null ? ($job->imap_host ?? MailboxConnection::oauthHost($provider))
                    : ($original['source_host'] ?? MailboxConnection::oauthHost($provider)),
                'login' => $original['source'] ?? $job->imap_login ?? $job->expected_source_email,
                'security' => $original === null ? ($job->imap_security ?? 'tls') : ($original['source_security'] ?? 'tls'),
                'subject' => $original === null ? $job->oauth_subject : ($original['source_subject'] ?? null),
            ];
        }
        if ($context['target'] === 'destination') {
            $job = self::destinationJob($context['migration']);
            $original = self::destinationScope($job, $context['reconnect']);
            if ($original !== null) {
                return (object) [
                    'provider' => $original['destination_provider'] ?? 'imap', 'host' => $original['destination_host'],
                    'login' => $original['destination'], 'security' => $original['destination_security'] ?? 'tls',
                    'subject' => $original['destination_subject'] ?? null,
                ];
            }
        }

        return null;
    }

    private static function matches(object $account, object $expected): bool
    {
        return $account->provider === $expected->provider && $account->host === $expected->host
            && $account->security === $expected->security && ($account->subject ?? null) === ($expected->subject ?? null)
            && ($account->provider === 'imap' ? $account->login === $expected->login : SourceMailbox::matches($account->login, $expected->login));
    }

    private static function createSource(string $name, object $account, ?array $folders): string
    {
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $id = (string) Str::uuid();
        DB::table('migration_requests')->insert(self::sourceValues($account, $folders) + [
            'id' => $id, 'name' => $name, 'invitation_hash' => hash('sha256', random_bytes(32)),
            'operator_source' => true, 'status' => 'awaiting_start', 'start_policy' => 'manual', 'google_oauth' => true,
            'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private static function sourceValues(object $account, ?array $folders): array
    {
        $imap = $account->provider === 'imap';

        return [
            'source_provider' => $account->provider, 'source_mailbox_id' => $imap ? null : $account->id,
            'expected_source_email' => $account->login, 'google_authorized_email' => $account->login,
            'google_connection_id' => (string) Str::uuid(), 'oauth_subject' => $account->subject ?? null,
            'authorized_at' => now(), 'google_token' => $account->google_token ?? null,
            'google_token_expires_at' => $account->google_token_expires_at ?? null,
            'source_folders' => $folders === null ? null : json_encode(['mailboxes' => $folders], JSON_THROW_ON_ERROR),
            'imap_host' => $imap ? $account->host : null, 'imap_login' => $imap ? $account->login : null,
            'imap_security' => $imap ? $account->security : null, 'imap_port' => $imap ? ImapEndpoint::port($account->security) : null,
            'imap_password' => $imap ? $account->encrypted_password : null,
        ];
    }

    private static function migration(string $id): \Illuminate\Database\Query\Builder
    {
        abort_unless(config('migrator.start_policy') === 'manual' && MailboxConnection::available(), 409);
        return DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->where('start_policy', 'manual')->whereNull('archived_at')->where('expires_at', '>', now());
    }

    private static function destinationJob(string $id): object
    {
        $job = self::migration($id)->first();
        abort_unless($job !== null && (in_array($job->status, ['awaiting_start', 'preflight_failed', 'test_failed'], true)
            || MigrationVerification::eligible($job) !== null), 409);

        return $job;
    }

    private static function destinationScope(object $job, bool $reconnect): ?array
    {
        return MigrationRetry::scope($job->id) ?? ($reconnect ? TestJobScope::decode($job->test_job_scope) : null);
    }

    private static function reconnectableSource(string $id): \Illuminate\Database\Query\Builder
    {
        return self::migration($id)->whereIn('status', ['awaiting_start', 'preflight_failed', 'test_failed', 'cancelled'])
            ->where(fn ($source) => $source->where('operator_source', true)
                ->orWhere(fn ($imap) => $imap->where('source_provider', 'imap')->whereNotNull('imap_host')->whereNotNull('imap_login')));
    }

    private static function returnUrl(array $context): string
    {
        return match ($context['target']) {
            'new' => route('operator.new', absolute: false),
            'saved' => route('operator.destinations', absolute: false),
            default => route('operator.setup', ['id' => $context['migration']], false),
        };
    }
}
