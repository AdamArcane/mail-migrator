<?php

namespace App\Http;

use App\Support\GoogleImapFolders;
use App\Support\CopyControls;
use App\Support\HostedCredits;
use App\Support\HostedWorkspace;
use App\Support\MigrationDestination;
use App\Support\MigrationMonitoring;
use App\Support\MigrationFollowUpSettings;
use App\Support\MigrationRetry;
use App\Support\MigrationVerification;
use App\Support\MailboxConnection;
use App\Support\SupportedSourceProviders;
use App\Support\SourceFolders;
use App\Support\SourceMailbox;
use App\Support\SourceConnection;
use App\Support\TokenRefreshFailure;
use App\Support\TestInvitation;
use App\Support\TestJobScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use RuntimeException;

final class OperatorController
{
    private const POLICY = "default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function index(Request $request): Response
    {
        $this->authorize($request);
        $archivedView = $request->routeIs('operator.archived');

        $input = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', Rule::in(array_keys(\App\Support\MigrationPresentation::FILTERS))]]);
        $query = DB::table('migration_requests')->where('google_oauth', true);
        $archivedView ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        $search = trim($input['q'] ?? '');
        if ($search !== '') {
            $query->where(fn (Builder $q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('google_authorized_email', 'like', '%'.$search.'%'));
        }
        if ($status = $input['status'] ?? '') {
            \App\Support\MigrationPresentation::filter($query, $status);
        }

        $jobs = $query->latest('created_at')->orderBy('id')->select([
            'id', 'name', 'status', 'start_policy', 'archived_at', 'expires_at', 'google_token_expires_at', 'google_authorized_email', 'expected_source_email', 'google_refresh_token_expires_at', ...$this->operatorSourceColumns(), 'source_provider', 'imap_host', 'imap_port', 'imap_security', 'imap_login',
            'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied', 'test_failure_reason', 'monitoring_status',
            'monitoring_attempt_id', 'monitoring_ends_at', 'monitoring_checked_at',
        ])->addSelect([
            'verified_missing' => DB::table('migration_attempts')->select('messages_total')
                ->whereColumn('migration_attempts.id', 'migration_requests.active_attempt_id')->where('kind', 'verify')->where('status', 'succeeded'),
            'monitoring_attempt_kind' => DB::table('migration_attempts')->select('kind')
                ->whereColumn('migration_attempts.id', 'migration_requests.monitoring_attempt_id')
                ->whereColumn('migration_attempts.request_id', 'migration_requests.id'),
        ])->selectRaw('operator_invitation_token IS NOT NULL AS has_operator_links')
            ->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->selectRaw('imap_password IS NOT NULL AS imap_has_password')
            ->paginate(20)->withQueryString();
        $followUpIds = $archivedView || config('migrator.start_policy') !== 'manual' || $jobs->isEmpty() ? []
            : MigrationMonitoring::retained()->whereIn('id', $jobs->pluck('id'))->get()
                ->filter(MigrationMonitoring::canStart(...))->pluck('id', 'id')->all();

        return response()->view('operator', [
            'jobs' => $jobs,
            'followUpIds' => $followUpIds,
            'enabled' => \App\Support\SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual',
            'archivedView' => $archivedView,
        ], headers: [
            'Content-Security-Policy' => self::POLICY,
            'Cache-Control' => 'no-store',
        ]);
    }

    public function overview(Request $request): Response
    {
        $this->authorize($request);
        $base = DB::table('migration_requests')->where('google_oauth', true)->whereNull('archived_at');
        $counts = [];
        foreach (\App\Support\MigrationPresentation::FILTERS as $key => $label) {
            $counts[$key] = \App\Support\MigrationPresentation::filter(clone $base, $key)->count();
        }
        return response()->view('operator-overview', [
            'counts' => $counts,
            'attention' => \App\Support\MigrationPresentation::filter(clone $base, 'attention')->latest('created_at')->limit(5)->get(['id', 'name', 'status']),
            'activeJobs' => \App\Support\MigrationPresentation::filter(clone $base, 'active')->latest('created_at')->limit(5)->get(['id', 'name', 'status']),
            'enabled' => \App\Support\SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual',
        ], headers: ['Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store']);
    }

    public function destinations(Request $request): Response
    {
        $this->authorize($request);
        return response()->view('operator-destinations', [
            'saved' => $this->savedDestinations(),
            'mailboxesAvailable' => MailboxConnection::available(),
        ], headers: ['Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store']);
    }

    public function saveDestination(Request $request): RedirectResponse
    {
        $this->authorize($request);
        $input = $request->validate(MigrationDestination::rules());
        MigrationDestination::save(strtolower($input['host']), $input['login'], Crypt::encryptString($input['password']));
        $request->session()->flash('operator_notice', 'Destination saved.');

        return new RedirectResponse(route('operator.destinations', absolute: false), 303);
    }

    public function setup(Request $request, string $id, GoogleImapFolders $imap): Response
    {
        $this->authorize($request);
        $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->select([
                'id', 'name', 'status', 'start_policy', 'archived_at', 'expires_at', 'google_authorized_email', 'google_oauth',
                'google_token_expires_at', 'test_job_scope', 'test_failure_reason', 'expected_source_email', 'auto_start_after_preflight',
                'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied', 'google_refresh_token_expires_at', ...$this->operatorSourceColumns(), 'source_provider', 'imap_host', 'imap_port', 'imap_security', 'imap_login', 'cancel_requested_at', 'cancelled_at', 'recipient_note', 'monitoring_hours', 'monitoring_status',
                'monitoring_ends_at', 'monitoring_attempt_id', 'monitoring_checked_at', 'monitoring_copied', 'monitoring_failure', 'credentials_retained_until',
            ])->selectRaw('operator_invitation_token IS NOT NULL AS has_operator_links')
                ->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->selectRaw('imap_password IS NOT NULL AS imap_has_password')->first();
        abort_if($job === null, 404);

        $retryScope = MigrationRetry::scope($id);
        $active = Carbon::parse($job->expires_at)->isFuture();
        $fresh = SourceConnection::usable($job);
        $enabled = config('migrator.start_policy') === 'manual' && $job->start_policy === 'manual';
        $sourceApproved = SourceConnection::matches($job);
        $folders = null;
        $sourceReviewToken = null;
        $credentialError = null;
        if ($job->archived_at === null && $active && $fresh && $enabled && $sourceApproved && $job->status === 'awaiting_start' && $retryScope === null) {
            try {
                $connection = app(SourceConnection::class)->fresh($id);
                $eligible = $this->readyToStart($id, now());
                if ($connection->google_authorized_email === $job->google_authorized_email) {
                    $sourceReviewToken = SourceMailbox::reviewToken($id, $connection);
                    $folders = $this->discoverFolders($eligible, $connection, $imap, $request->boolean('refresh_folders'));
                }
            } catch (TokenRefreshFailure $error) {
                $fresh = ! $error->permanent;
                $credentialError = $error->permanent
                    ? SourceConnection::label($job).' connection needs to be renewed.'
                        .($job->operator_source ? '' : ' Ask the recipient to reconnect.')
                    : 'Source authorization could not be renewed right now. Refresh setup to try again.';
            }
        }

        $preflightJob = DB::table('migration_requests')->where('id', $id)->first();
        $draft = MailboxConnection::find($preflightJob->destination_draft_id ?? null);
        $verifyScope = $enabled && $fresh ? MigrationVerification::eligible($preflightJob) : null;
        $verifyDestination = $verifyScope === null ? null : MigrationDestination::savedConnection($preflightJob, $verifyScope);
        $savedRetryScope = MigrationRetry::eligibleScope($preflightJob, $retryScope);
        $retryDestination = $savedRetryScope === null || MigrationMonitoring::needsDestinationReconnect($preflightJob)
            ? null : MigrationDestination::savedConnection($preflightJob, $savedRetryScope);
        $retryDestinationMissing = $savedRetryScope !== null && ($savedRetryScope['managed_destination'] ?? false)
            && $retryDestination === null;
        $preflight = DB::table('migration_attempts')->where('id', $preflightJob->active_attempt_id)
            ->where('request_id', $id)->where('kind', 'preflight')->first();

        return response()->view('operator-setup', [
            'progress' => \App\Support\MigrationProgress::forRequest($id),
            'attempts' => DB::table('migration_attempts')->where('request_id', $id)->orderByDesc('started_at')->get(),
            'connectionEvents' => DB::table('source_connection_events')->where('request_id', $id)->latest('created_at')->orderByDesc('id')->limit(10)->get(),
            'job' => $job,
            'followUpSettings' => MigrationFollowUpSettings::get(),
            'canStartFollowUp' => MigrationMonitoring::canStart($preflightJob),
            'canRecoverFollowUp' => MigrationMonitoring::canRecover($preflightJob, $retryScope),
            'monitoringAttemptKind' => $job->monitoring_attempt_id === null ? null : DB::table('migration_attempts')
                ->where('request_id', $id)->where('id', $job->monitoring_attempt_id)->value('kind'),
            'retryScope' => $retryScope,
            'savedRetryScope' => $savedRetryScope,
            'retrySourceMatches' => $savedRetryScope === null || SourceConnection::matchesScope($preflightJob, $savedRetryScope),
            'retryNeedsPassword' => $retryDestinationMissing && ($savedRetryScope['destination_provider'] ?? 'imap') === 'imap',
            'retryNeedsDestination' => $retryDestinationMissing && ($savedRetryScope['destination_provider'] ?? 'imap') !== 'imap',
            'scope' => $retryScope ?? TestJobScope::decode($job->test_job_scope),
            'active' => $active,
            'fresh' => $fresh,
            'enabled' => $enabled,
            'sourceApproved' => $sourceApproved,
            'sourceReviewToken' => $sourceReviewToken,
            'credentialError' => $credentialError,
            'copyLimits' => $job->archived_at === null && $active && $fresh ? \App\Support\WorkerLimits::forRequest($job) : null,
            'preflightCurrent' => $job->archived_at === null ? \App\Support\MigrationPreflight::current($preflightJob, $preflightJob->active_attempt_id) : null,
            'preflightRequired' => HostedWorkspace::enabled() || $retryScope === null || isset($retryScope['folder_tree']) || (bool) config('migrator.preflight_required', true),
            'hasMailboxCredit' => $job->status !== 'preflight_ready' || HostedCredits::covers($id),
            'preflight' => $preflight,
            'verifyScope' => $verifyScope,
            'verifyNeedsPassword' => $verifyScope !== null && ($verifyScope['managed_destination'] ?? false)
                && ($verifyScope['destination_provider'] ?? 'imap') === 'imap' && $verifyDestination === null,
            'verifyNeedsDestination' => $verifyScope !== null && ($verifyScope['destination_provider'] ?? 'imap') !== 'imap'
                && $verifyDestination === null,
            'destinations' => TestJobScope::destinations(),
            'savedDestinations' => $this->savedDestinations(),
            'mailboxesAvailable' => MailboxConnection::available(),
            'destinationDraft' => $draft === null ? null : (object) array_intersect_key((array) $draft, array_flip([
                'id', 'login', 'host', 'provider', 'security', 'subject',
            ])),
            'draftUsable' => MailboxConnection::destinationUsable($draft),
            'destinationOAuth' => isset($preflightJob->destination_mailbox_id),
            'folders' => $folders === null ? null : SourceFolders::tree($folders),
            'selectableFolderNames' => array_values(array_unique(array_column(array_filter($folders ?? [],
                fn (array $folder) => $folder['selectable'] && SourceFolders::validName($folder['name'])), 'name'))),
        ], headers: ['Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store']);
    }

    public function newInvitation(Request $request): Response
    {
        $this->authorize($request);

        return response()->view('operator-create', [
            'enabled' => SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual',
            'saved' => $this->savedDestinations(),
            'mailboxesAvailable' => MailboxConnection::available(),
        ], headers: ['Content-Security-Policy' => self::POLICY]);
    }

    public function create(Request $request): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual', 409);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'provider' => ['sometimes', 'string', Rule::in(['google', 'imap'])],
            'source_mode' => ['sometimes', Rule::in(['saved', 'new', 'invite'])],
            'source_mailbox' => ['required_if:source_mode,saved', 'nullable', 'integer'],
        ]);
        $mode = $input['source_mode'] ?? 'invite';
        abort_unless($mode === 'invite' || MailboxConnection::available(), 409, 'Shared mailboxes are unavailable until the database is updated.');
        if ($mode === 'new') {
            return OperatorMailboxController::begin($request, ['target' => 'new', 'name' => $input['name']]);
        }
        if ($mode === 'saved') {
            return app(OperatorMailboxController::class)->useSaved($request, $input['name'], (int) $input['source_mailbox']);
        }
        $invite = TestInvitation::issue('manual', true, $input['name']);

        return new RedirectResponse(route('operator.links', ['id' => $invite['id']], false), 303);
    }

    public function links(Request $request, string $id): Response
    {
        $this->authorize($request);
        $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->whereNull('archived_at')->where('expires_at', '>', now())->whereNotNull('operator_invitation_token')
            ->first(['name', 'operator_invitation_token', 'expected_source_email', 'google_authorized_email']);
        abort_if($job === null, 404);
        $token = Crypt::decryptString($job->operator_invitation_token);
        $origin = rtrim(config('app.url'), '/');

        return response()->view($request->boolean('modal') ? 'operator-links-content' : 'operator-invite', [
            'name' => $job->name,
            'sourceEmail' => $job->google_authorized_email,
            'invite' => $origin.route('invite', ['token' => $token], false),
            'embed' => $origin.route('invite.embed', ['token' => $token], false),
        ], headers: [
            'Content-Security-Policy' => self::POLICY,
            'Cache-Control' => 'no-store',
        ]);
    }

    public function archive(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\MigrationRecord::archive($id), 409,
            'Wait for the active transfer to stop before archiving this migration.');
        $request->session()->flash('operator_notice', 'Migration archived. Its status and history were preserved.');
        $request->session()->flash('operator_archive_undo_id', $id);
        return new RedirectResponse(route('operator.index', absolute: false), 303);
    }

    public function restore(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\MigrationRecord::restore($id), 409, 'This migration is no longer archived.');
        $request->session()->flash('operator_notice', 'Migration restored. Its previous status is active again.');
        $listRoute = $request->boolean('undo') ? 'operator.index' : 'operator.archived';
        return new RedirectResponse(route($listRoute, absolute: false), 303);
    }

    public function confirmDelete(Request $request, string $id): Response
    {
        $this->authorize($request);
        $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->first(['id', 'name', 'status', 'archived_at', 'monitoring_status']);
        abort_if($job === null, 404);
        abort_unless(\App\Support\MigrationRecord::canArchiveOrDelete($job), 409,
            'Wait for the active transfer to stop before deleting this migration.');
        return response()->view($request->boolean('modal') ? 'operator-delete-content' : 'operator-delete',
            ['job' => $job, 'inModal' => $request->boolean('modal')], headers: [
            'Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store',
        ]);
    }

    public function delete(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        $input = $request->validate(['confirmation' => ['required', Rule::in(['DELETE'])]]);
        abort_unless($input['confirmation'] === 'DELETE' && \App\Support\MigrationRecord::delete($id), 409,
            'Wait for the active transfer to stop before deleting this migration.');
        $request->session()->flash('operator_notice', 'Migration permanently deleted.');
        return new RedirectResponse(route('operator.index', absolute: false), 303);
    }

    public function start(Request $request, string $id, GoogleImapFolders $imap): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $now = now();
        $eligible = $this->readyToStart($id, $now);
        $connection = $eligible->first();
        $source = $connection->google_authorized_email ?? null;
        abort_unless($source !== null, 409, 'This request needs a fresh source connection or has already started.');
        $review = $request->input('source_review_token');
        abort_unless(is_string($review) && hash_equals(SourceMailbox::reviewToken($id, $connection), $review),
            409, 'The mailbox connection changed. Reopen setup and review the connected mailbox before starting.');
        abort_unless(SourceConnection::matches($connection), 409, 'Reconnect the source mailbox before continuing.');
        try {
            $connection = app(SourceConnection::class)->fresh($id);
        } catch (TokenRefreshFailure $error) {
            abort($error->permanent ? 409 : 503, $error->getMessage());
        }
        abort_unless(hash_equals(SourceMailbox::reviewToken($id, $connection), $review),
            409, 'The mailbox connection changed. Reopen setup before starting.');
        $folders = $this->discoverFolders($eligible, $connection, $imap);
        abort_if($folders === null, 409, 'Could not check the source folders. Reopen setup and refresh the list.');
        $selectable = [];
        foreach ($folders as $folder) {
            if ($folder['selectable'] && SourceFolders::validName($folder['name'])) {
                $selectable[$folder['name']] = true;
            }
        }

        // A retry reuses the immutable attempted scope, regardless of submitted fields.
        $retryScope = MigrationRetry::scope($id);
        if ($retryScope !== null) {
            abort_unless(SourceConnection::matchesScope($connection, $retryScope), 409, 'Reconnect the original source mailbox.');
            $draft = MailboxConnection::find($connection->destination_draft_id ?? null);
            $account = ($retryScope['managed_destination'] ?? false)
                ? $this->savedDestinations()->first(fn ($candidate) => ! $candidate->reconnect && MailboxConnection::matchesDestination($candidate, $retryScope))
                : null;
            $destination = $retryScope['destination'];
            if ($retryScope['managed_destination'] ?? false) {
                $destination = match (true) {
                    MailboxConnection::destinationUsable($draft)
                        && MailboxConnection::matchesDestination($draft, $retryScope) => 'connected:'.$draft->id,
                    $account !== null => 'saved:'.$account->id,
                    ($retryScope['destination_provider'] ?? 'imap') === 'imap' => 'new',
                    default => throw \Illuminate\Validation\ValidationException::withMessages(['destination' => 'Reconnect the original destination mailbox to resume.']),
                };
            }
            $request->merge([
                'folders' => $retryScope['folders'], 'destination' => $destination,
                'host' => $retryScope['destination_host'], 'login' => $retryScope['destination'],
                'security' => $retryScope['destination_security'] ?? 'tls', 'save_destination' => false,
                'date_from' => $retryScope['date_from'] ?? null,
                'date_through' => $retryScope['date_through'] ?? null,
                'folder_mapping' => implode("\n", array_map(fn ($source, $target) => $source.'='.$target,
                    array_keys($retryScope['folder_mapping'] ?? []), array_values($retryScope['folder_mapping'] ?? []))),
                'destination_root' => null,
                'folder_overrides' => null,
                'gmail_labels' => $retryScope['gmail_labels'] ?? 'folders',
            ]);
        }

        $destinations = TestJobScope::destinations();
        $saved = $this->savedDestinations()->keyBy(fn (object $account): string => 'saved:'.$account->id);
        $adding = $request->input('destination') === 'new';
        $draft = MailboxConnection::find($connection->destination_draft_id ?? null);
        $connected = $draft === null ? [] : ['connected:'.$draft->id => $draft];
        $destinationRules = $adding ? MigrationDestination::rules() + ['security' => ['sometimes', Rule::in(['tls', 'starttls'])]] : [];
        $input = $request->validate([
            'destination' => ['required', 'string', Rule::in(['new', ...array_keys($destinations), ...$saved->keys()->all(), ...array_keys($connected)])],
            'save_destination' => ['sometimes', 'boolean'],
            'monitoring_hours' => ['nullable', 'integer', 'min:1', 'max:'.MigrationFollowUpSettings::get()['max_monitoring_hours']],
            'folders' => ['required', 'array', 'list', 'min:1', 'max:'.SourceFolders::MAX_SELECTION],
            'folders.*' => ['bail', 'required', 'string', 'distinct:strict', function ($attribute, string $value, $fail) use ($selectable): void {
                if (! isset($selectable[$value])) {
                    $fail('Choose a selectable folder from the connected mailbox.');
                }
            }],
            'date_from' => ['nullable', 'string', 'max:10'],
            'date_through' => ['nullable', 'string', 'max:10'],
            'folder_mapping' => ['nullable', 'string', 'max:32768'],
            'destination_root' => ['nullable', 'string', 'max:8192'],
            'folder_overrides' => ['nullable', 'string', 'max:'.\App\Support\FolderPlan::MAX_BYTES],
            'gmail_labels' => ['nullable', 'string'],
        ] + $destinationRules);
        $controls = array_filter(
            CopyControls::fromInput($input, $input['folders'], ($connection->source_provider ?? 'google') === 'google'),
            fn ($value) => $value !== null && $value !== [] && $value !== 'folders',
        );
        $account = $connected[$input['destination']] ?? $saved->get($input['destination']);
        if ($account !== null && ($account->reconnect ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['destination' => 'Reconnect this mailbox in Mailboxes before using it.']);
        }
        $managed = $adding || $account !== null;
        $security = $adding ? ($input['security'] ?? 'tls') : ($account->security ?? 'tls');
        $scope = SourceConnection::scope($connection) + [
            'destination' => $adding ? $input['login'] : ($account->login ?? $input['destination']),
            'destination_host' => $adding ? strtolower($input['host']) : ($account->host ?? $destinations[$input['destination']]),
            'folders' => $input['folders'],
            ...$controls,
        ];
        $destinationProvider = $account->provider ?? 'imap';
        if ($account !== null && $destinationProvider !== 'imap') {
            $scope += MailboxConnection::destinationScope($account);
        } elseif ($security === 'starttls') {
            $scope += ['destination_port' => 143, 'destination_security' => 'starttls'];
        }
        if ($retryScope !== null) {
            $scope += array_intersect_key($retryScope, array_flip(['folder_tree', 'resolved_folder_plan']));
        } elseif (isset($input['folder_overrides']) || isset($input['destination_root'])) {
            if (! empty($scope['folder_mapping'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['folder_overrides' => 'Use the folder picker to submit mappings for this migration.']);
            }
            $scope['folder_tree'] = \App\Support\FolderPlan::fromEditor($input['destination_root'] ?? null,
                $input['folder_overrides'] ?? '[]', $input['folders']);
        }
        if (strcasecmp($scope['source_host'] ?? 'imap.gmail.com', $scope['destination_host']) === 0
            && ($scope['source'] === $scope['destination']
                || ((! SourceConnection::isImap($connection) || $destinationProvider !== 'imap')
                    && SourceMailbox::matches($scope['source'], $scope['destination'])))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['destination' => 'Choose a different destination mailbox. The source and destination are the same account.']);
        }
        $vmOverride = ! $managed && $draft !== null && MailboxConnection::matchesDestination($draft, $scope);
        $encrypted = $vmOverride ? $draft->encrypted_password : null;
        $oauth = null;
        if ($managed) {
            $scope['managed_destination'] = true;
            if ($destinationProvider !== 'imap') {
                $oauth = $account->connection_id ?? $account->id;
                try {
                    $credential = MailboxConnection::fresh($oauth);
                    abort_unless(MailboxConnection::matchesDestination($credential, $scope), 409, 'The destination connection changed.');
                } catch (TokenRefreshFailure $error) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['destination' => $error->permanent
                        ? 'Reconnect the destination mailbox before continuing.' : 'Could not check the destination connection. Try again shortly.']);
                }
            } else {
                $savedPassword = null;
                if (! $adding && ! isset($account->encrypted_password)) {
                    $savedAccount = DB::table('saved_destinations')->where('id', $account->id)
                        ->where('host', $account->host)->where('login', $account->login);
                    if (MailboxConnection::available()) {
                        $savedAccount->where('provider', 'imap')->where('security', $account->security);
                    }
                    $savedPassword = $savedAccount->value('encrypted_password');
                }
                $encrypted = $adding ? Crypt::encryptString($input['password']) : ($account->encrypted_password ?? $savedPassword);
                abort_if($encrypted === null, 409, 'This saved mailbox is unavailable.');
            }
        }
        $monitoringHours = $input['monitoring_hours'] ?? ($retryScope === null ? null : $connection->monitoring_hours);
        if ($monitoringHours !== null && ((! SourceConnection::isImap($connection) && ! SourceConnection::canRefresh($connection))
            || ($oauth !== null && ! \App\Support\GoogleCredentials::canRefresh($credential)))) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'monitoring_hours' => 'Reconnect the mailbox with renewable authorization to enable monitoring.',
            ]);
        }
        if ($monitoringHours !== null && $encrypted === null && $oauth === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'monitoring_hours' => 'Choose a saved, connected, or new destination to enable monitoring.',
            ]);
        }
        $save = $adding && ($input['save_destination'] ?? false);
        $draftId = $vmOverride || isset($connected[$input['destination']]) ? $draft->id : null;
        $preflight = HostedWorkspace::enabled() || isset($scope['folder_tree']) || (bool) config('migrator.preflight_required', true);
        $autoStart = $preflight && $request->boolean('auto_start_after_preflight');
        DB::transaction(function () use ($id, $connection, $scope, $encrypted, $save, $preflight, $autoStart, $oauth, $security, $draftId, $monitoringHours): void {
            $now = now();
            $eligible = $this->readyToStart($id, $now)
                ->where('google_token', $connection->google_token)->where('imap_password', $connection->imap_password)->where('google_connection_id', $connection->google_connection_id)
                ->where('source_folders', $connection->source_folders);
            $destinationValues = [];
            if (MailboxConnection::available()) {
                $eligible->where('destination_draft_id', $connection->destination_draft_id);
                $destinationValues = ['destination_mailbox_id' => $oauth, 'destination_draft_id' => $draftId];
            }
            $updated = $eligible->update($destinationValues + [
                    'test_job_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
                    'destination_password' => $encrypted,
                    'status' => $preflight ? 'preflight_requested' : 'test_requested',
                    'auto_start_after_preflight' => $autoStart,
                    'monitoring_hours' => $monitoringHours,
                    'approved_preflight_id' => null,
                    'queued_at' => $now,
                    'updated_at' => $now,
                ]);
            abort_unless($updated === 1, 409, 'This request needs a fresh source connection or has already started.');
            abort_if($oauth !== null && MailboxConnection::find($oauth) === null, 409, 'The destination connection is unavailable.');
            if ($save) {
                MailboxConnection::save((object) [
                    'host' => $scope['destination_host'], 'login' => $scope['destination'],
                    'provider' => 'imap', 'security' => $security, 'encrypted_password' => $encrypted,
                ]);
            }
        });
        $notice = match (true) {
            $autoStart => 'Preflight queued. The migration will start automatically if the checks pass.',
            $preflight => 'Preflight queued. Review and approve the results to start the migration.',
            $retryScope !== null => 'Migration queued to resume with the original destination and folders.',
            default => 'Migration queued. The worker will pick it up shortly.',
        };
        $request->session()->flash('operator_notice', $notice);

        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function updatePreflightAutoStart(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $input = $request->validate(['auto_start_after_preflight' => ['required', 'boolean']]);
        $autoStart = (bool) $input['auto_start_after_preflight'];
        $updated = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->where('start_policy', 'manual')->whereNull('archived_at')->where('expires_at', '>', now())
            ->whereIn('status', ['preflight_requested', 'preflight_running'])
            ->update(['auto_start_after_preflight' => $autoStart, 'updated_at' => now()]);
        $request->session()->flash('operator_notice', match (true) {
            $updated !== 1 => 'The auto-start setting could not be changed. Check the current migration status below.',
            $autoStart => 'Auto-start is on. The migration will start if preflight passes.',
            default => 'Auto-start is off. You can review and approve the migration after preflight.',
        });
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function approvePreflight(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        $input = $request->validate(['preflight_id' => ['required', 'uuid']]);
        DB::transaction(function () use ($id, $input): void {
            $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
                ->where('start_policy', 'manual')->whereNull('archived_at')->where('status', 'preflight_ready')->where('expires_at', '>', now())->first();
            abort_unless(config('migrator.start_policy') === 'manual' && $job !== null
                && $job->active_attempt_id === $input['preflight_id']
                && \App\Support\MigrationPreflight::current($job, $input['preflight_id']) !== null,
                409, 'The preflight is no longer current. Run preflight again before approving.');
            if (! HostedCredits::covers($id)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['credits' => 'A mailbox credit is required to start this migration.']);
            }
            $updated = DB::table('migration_requests')->where('id', $id)->where('status', 'preflight_ready')
                ->whereNull('archived_at')
                ->where('google_connection_id', $job->google_connection_id)->where('active_attempt_id', $input['preflight_id'])
                ->update(['status' => 'test_requested', 'approved_preflight_id' => $input['preflight_id'],
                    'queued_at' => now(), 'updated_at' => now()]);
            abort_unless($updated === 1, 409);
        });
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function resetPreflight(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        $updated = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->whereNull('archived_at')
            ->whereIn('status', ['preflight_ready', 'preflight_failed', 'preflight_requested'])
            ->where('expires_at', '>', now())->update([
                'status' => 'awaiting_start', 'approved_preflight_id' => null,
                'destination_password' => null, 'updated_at' => now(),
            ]);
        abort_unless($updated === 1, 409);
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function cancel(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\MigrationCancellation::request($id), 409,
            'This migration is no longer eligible for cancellation. Refresh its details.');
        $request->session()->flash('operator_notice', 'Cancellation recorded. Running work must stop before this migration can be resumed.');
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function monitoringForm(Request $request, string $id): Response|RedirectResponse
    {
        $this->authorize($request);
        $job = MigrationMonitoring::retained()->where('id', $id)->first();
        abort_unless($job !== null && MigrationMonitoring::canStart($job), 409,
            'Retained mailbox access is unavailable, or follow-up work is already scheduled.');

        if (! $request->boolean('modal')) {
            return redirect(route('operator.setup', ['id' => $id], false).'#follow-up-hours');
        }

        return response()->view('migration-monitoring-form', [
            'migrationId' => $job->id,
            'migrationName' => $job->name ?: 'Unnamed migration',
            'followUpSettings' => MigrationFollowUpSettings::get(),
            'durationFieldId' => 'menu-follow-up-hours',
        ], headers: ['Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store']);
    }

    public function startFollowUp(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        try {
            $input = $request->validate([
                'follow_up' => ['required', Rule::in(['rerun', 'monitor'])],
                'monitoring_hours' => ['exclude_unless:follow_up,monitor', 'required', 'integer', 'min:1',
                    'max:'.MigrationFollowUpSettings::get()['max_monitoring_hours']],
            ]);
        } catch (\Illuminate\Validation\ValidationException $error) {
            throw $error->redirectTo(route('operator.setup', ['id' => $id], false).'#follow-up-hours');
        }
        abort_unless(MigrationMonitoring::start($id, $input['monitoring_hours'] ?? null), 409,
            'Retained mailbox access is unavailable, or follow-up work is already scheduled.');

        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function stopMonitoring(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(MigrationMonitoring::stop($id), 409, 'This migration has no active monitoring window.');

        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function recoverFollowUp(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(MigrationMonitoring::prepareRecovery($id), 409, 'This follow-up is no longer eligible for recovery. Refresh its details.');
        $request->session()->flash('operator_notice', 'Check the original mailbox connections, then run preflight to resume.');

        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function pause(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\MigrationPause::request($id), 409,
            'This migration can no longer be paused. Refresh its details.');
        $request->session()->flash('operator_notice', 'Pause requested. Wait for the active transfer to stop before resuming.');
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function resume(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\MigrationPause::resume($id), 409,
            'This migration is not ready to resume. Refresh its details.');
        $request->session()->flash('operator_notice', 'Review the saved destination and folders, then run the required checks to resume.');
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function verifyOnly(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $job = DB::table('migration_requests')->where('id', $id)->first();
        $scope = $job === null ? null : MigrationVerification::eligible($job);
        abort_unless($scope !== null && SourceConnection::usable($job), 409, 'This migration is not ready for verification.');
        $destination = MigrationDestination::savedConnection($job, $scope);
        $oauth = ($scope['destination_provider'] ?? 'imap') !== 'imap';
        $password = $destination->encrypted_password ?? null;
        if ($oauth && $destination === null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['verification' => 'Reconnect the original destination mailbox to verify it.']);
        }
        if (($scope['managed_destination'] ?? false) && ! $oauth && $password === null) {
            $input = $request->validate(['password' => MigrationDestination::rules()['password']]);
            $password = Crypt::encryptString($input['password']);
        }
        $eligible = DB::table('migration_requests')->where('id', $id)->where('status', $job->status)
            ->where('active_attempt_id', $job->active_attempt_id)->where('test_job_scope', $job->test_job_scope)
            ->where('google_connection_id', $job->google_connection_id)->whereNull('archived_at')->where('expires_at', '>', now());
        $credentials = ['destination_password' => $password];
        if (MailboxConnection::available()) {
            $eligible->where('destination_draft_id', $job->destination_draft_id);
            $credentials['destination_mailbox_id'] = $oauth ? $destination->id : null;
        }
        abort_unless($eligible->update($credentials + [
            'test_job_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
            'status' => 'verify_requested', 'approved_preflight_id' => null, 'queued_at' => now(), 'updated_at' => now(),
        ]) === 1, 409, 'The migration changed. Reopen its details to verify.');
        $request->session()->flash('operator_notice', 'Read-only verification queued for the original mailboxes and folders.');

        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function retryWithConnection(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $eligible = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->where('start_policy', 'manual')->whereNull('archived_at')->whereIn('status', MigrationRetry::READY)
            ->where('expires_at', '>', now());
        $job = $eligible->first();
        abort_unless($job !== null, 409, 'This migration has changed. Reopen its details before retrying.');
        $attemptedScope = MigrationRetry::scope($id);
        $scope = MigrationRetry::eligibleScope($job, $attemptedScope);
        $needsSetup = $scope === null && $job->status === 'test_failed' && $job->test_job_scope === null && $attemptedScope === null;
        abort_unless($scope !== null || $needsSetup, 409, 'The saved migration scope is unavailable.');
        $redirect = redirect(route('operator.setup', ['id' => $id], false), 303);
        if (! SourceConnection::usable($job) || ($scope !== null && ! SourceConnection::matchesScope($job, $scope))) {
            return $redirect->withErrors(['retry_source' => 'Reconnect the original source mailbox to continue.']);
        }

        try {
            $connection = app(SourceConnection::class)->fresh($id);
        } catch (TokenRefreshFailure $error) {
            return $error->permanent
                ? $redirect->withErrors(['retry_source' => 'Source access expired. Reconnect the original source mailbox.'])
                : $redirect->withErrors(['retry' => SourceConnection::label($job).' could not be reached. Try again shortly.']);
        }
        abort_unless($connection->google_connection_id === $job->google_connection_id
            && ($scope === null || SourceConnection::matchesScope($connection, $scope)), 409, 'The source connection changed. Reopen migration details.');

        $destination = $scope === null || MigrationMonitoring::needsDestinationReconnect($job)
            ? null : MigrationDestination::savedConnection($job, $scope);
        $oauth = ($scope['destination_provider'] ?? 'imap') !== 'imap';
        $password = $destination->encrypted_password ?? null;
        if ($oauth) {
            if ($destination === null) {
                return $redirect->withErrors(['retry_destination' => 'Reconnect the original destination mailbox to continue.']);
            }
            try {
                $destination = MailboxConnection::fresh($destination->id);
            } catch (TokenRefreshFailure $error) {
                return $error->permanent
                    ? $redirect->withErrors(['retry_destination' => 'Destination access expired. Reconnect the original destination mailbox.'])
                    : $redirect->withErrors(['retry' => 'Could not check the destination connection. Try again shortly.']);
            }
            abort_unless(MailboxConnection::matchesDestination($destination, $scope), 409, 'The destination connection changed.');
        } elseif (($scope['managed_destination'] ?? false) && $password === null) {
            $input = $request->validateWithBag('retry', ['password' => MigrationDestination::rules()['password']]);
            $password = Crypt::encryptString($input['password']);
        }

        $credentials = ['destination_password' => $password];
        if (MailboxConnection::available()) {
            $eligible->where('destination_draft_id', $job->destination_draft_id)
                ->where('destination_mailbox_id', $job->destination_mailbox_id)
                ->where('source_mailbox_id', $job->source_mailbox_id);
            $credentials['destination_mailbox_id'] = $oauth ? $destination->id : null;
        }
        $autoStart = $scope !== null && $request->boolean('auto_start_after_preflight');
        $updated = $eligible->where('status', $job->status)->where('active_attempt_id', $job->active_attempt_id)
            ->where('test_job_scope', $job->test_job_scope)->where('google_connection_id', $connection->google_connection_id)
            ->where('google_token', $connection->google_token)->where('imap_password', $connection->imap_password)
            ->update($credentials + [
                'test_job_scope' => $scope === null ? null : json_encode($scope, JSON_THROW_ON_ERROR),
                'status' => $needsSetup ? 'awaiting_start' : 'preflight_requested', 'approved_preflight_id' => null,
                'auto_start_after_preflight' => $autoStart, 'queued_at' => $needsSetup ? null : now(), 'updated_at' => now(),
                'test_failure_reason' => null, 'test_messages_copied' => null,
                'test_messages_skipped' => null, 'test_rerun_copied' => null,
            ]);
        abort_unless($updated === 1, 409, 'The migration changed. Reopen its details before retrying.');

        return $redirect;
    }

    public function requestFreshAuthorization(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual', 409);

        $now = now();
        $eligible = DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')->whereNull('archived_at')
            ->whereIn('status', ['test_failed', 'preflight_failed', 'cancelled'])->where('expires_at', '>', $now);
        if (MailboxConnection::available()) {
            $eligible->where('operator_source', false);
        }
        $updated = $eligible->update(SourceConnection::clear() + [
                'google_connection_id' => null,
                'status' => 'awaiting_authorization',
                'authorized_at' => null,
                'google_authorized_email' => null,
                'queued_at' => null,
                'google_state_hash' => null,
                'google_token' => null,
                'google_token_expires_at' => null,
                'source_folders' => null,
                'destination_password' => null,
                'test_failure_reason' => null,
                'test_messages_copied' => null,
                'test_messages_skipped' => null,
                'test_rerun_copied' => null,
                'updated_at' => $now,
            ]);
        abort_unless($updated === 1, 409);
        $request->session()->flash('operator_notice', 'The invitation is ready for a new source connection. Use the existing link; preflight and operator approval are still required.');

        return new RedirectResponse(route('operator.index', absolute: false), 303);
    }

    private function readyToStart(string $id, Carbon $now): Builder
    {
        return SourceConnection::whereUsable(DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')->whereNull('archived_at')
            ->whereColumn('google_authorized_email', 'expected_source_email')
            ->where('status', 'awaiting_start')->where('expires_at', '>', $now));
    }

    private function discoverFolders(
        Builder $eligible,
        object $connection,
        GoogleImapFolders $imap,
        bool $refresh = false,
    ): ?array {
        $cached = $connection->source_folders === null ? null
            : json_decode($connection->source_folders, true, flags: JSON_THROW_ON_ERROR);
        if (! $refresh && isset($cached['mailboxes'])) {
            return $cached['mailboxes'];
        }
        try {
            if (SourceConnection::isCustomOAuth($connection)) {
                $profile = \App\Support\CustomOAuthSource::find($connection->source_provider);
                if ($profile === null) {
                    throw new \RuntimeException('Source provider unavailable.');
                }
                $imap = new \App\Support\CustomOAuthImapFolders($profile->host);
            }
            $folders = SourceConnection::isImap($connection)
                ? app(\App\Support\GenericImapFolders::class)->discover($connection->imap_host, $connection->imap_login, Crypt::decryptString($connection->imap_password), (int) $connection->imap_port, $connection->imap_security)
                : (($connection->source_provider ?? 'google') === 'microsoft'
                    ? app(\App\Support\MicrosoftImapFolders::class) : $imap)->discover($connection->google_authorized_email, Crypt::decryptString($connection->google_token));
            $snapshot = json_encode(['mailboxes' => $folders], JSON_THROW_ON_ERROR);
        } catch (RuntimeException) {
            $folders = $snapshot = null;
        }

        $updated = (clone $eligible)->where('google_token', $connection->google_token)
            ->where('source_folders', $connection->source_folders)->update(['source_folders' => $snapshot]);
        if ($updated !== 1) {
            return null;
        }
        $connection->source_folders = $snapshot;

        return $folders;
    }

    private function operatorSourceColumns(): array
    {
        return MailboxConnection::available() ? ['operator_source', 'source_mailbox_id'] : [DB::raw('0 AS operator_source')];
    }

    private function savedDestinations(): \Illuminate\Support\Collection
    {
        return MailboxConnection::saved();
    }

    private function authorize(Request $request): void
    {
        \App\Support\OperatorAccess::authorize($request);
    }
}
