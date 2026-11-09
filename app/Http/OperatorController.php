<?php

namespace App\Http;

use App\Support\GoogleImapFolders;
use App\Support\CopyControls;
use App\Support\MigrationDestination;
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

        return response()->view('operator', [
            'jobs' => $query->latest('created_at')->orderBy('id')->select([
                    'id', 'name', 'status', 'start_policy', 'archived_at', 'expires_at', 'google_token_expires_at', 'google_authorized_email', 'expected_source_email', 'google_refresh_token_expires_at', 'source_provider', 'imap_host', 'imap_port', 'imap_security', 'imap_login',
                    'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied', 'test_failure_reason',
                ])->selectRaw('operator_invitation_token IS NOT NULL AS has_operator_links')
                ->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->selectRaw('imap_password IS NOT NULL AS imap_has_password')->paginate(20)->withQueryString(),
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
                'google_token_expires_at', 'test_job_scope', 'test_failure_reason', 'expected_source_email',
                'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied', 'google_refresh_token_expires_at', 'source_provider', 'imap_host', 'imap_port', 'imap_security', 'imap_login', 'cancel_requested_at', 'cancelled_at', 'recipient_note',
            ])->selectRaw('operator_invitation_token IS NOT NULL AS has_operator_links')
                ->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->selectRaw('imap_password IS NOT NULL AS imap_has_password')->first();
        abort_if($job === null, 404);

        $retryScope = \App\Support\MigrationRetry::scope($id);
        $active = Carbon::parse($job->expires_at)->isFuture();
        $fresh = SourceConnection::usable($job);
        $enabled = config('migrator.start_policy') === 'manual' && $job->start_policy === 'manual';
        $sourceApproved = SourceConnection::matches($job);
        $folders = null;
        $sourceReviewToken = null;
        $credentialError = null;
        if ($job->archived_at === null && $active && $fresh && $enabled && $sourceApproved && $job->status === 'awaiting_start') {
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
                    ? SourceConnection::label($job).' connection needs to be renewed. Ask the recipient to reconnect.'
                    : 'Source authorization could not be renewed right now. Refresh setup to try again.';
            }
        }

        $preflightJob = DB::table('migration_requests')->where('id', $id)->first();
        $preflight = DB::table('migration_attempts')->where('id', $preflightJob->active_attempt_id)
            ->where('request_id', $id)->where('kind', 'preflight')->first();

        return response()->view('operator-setup', [
            'progress' => \App\Support\MigrationProgress::forRequest($id),
            'attempts' => DB::table('migration_attempts')->where('request_id', $id)->orderByDesc('started_at')->get(),
            'connectionEvents' => DB::table('source_connection_events')->where('request_id', $id)->latest('created_at')->orderByDesc('id')->limit(10)->get(),
            'job' => $job,
            'retryScope' => $retryScope,
            'scope' => $retryScope ?? TestJobScope::decode($job->test_job_scope),
            'active' => $active,
            'fresh' => $fresh,
            'enabled' => $enabled,
            'sourceApproved' => $sourceApproved,
            'sourceReviewToken' => $sourceReviewToken,
            'credentialError' => $credentialError,
            'copyLimits' => $job->archived_at === null && $active && $fresh ? \App\Support\WorkerLimits::forRequest($job) : null,
            'preflightCurrent' => $job->archived_at === null ? \App\Support\MigrationPreflight::current($preflightJob, $preflightJob->active_attempt_id) : null,
            'preflightRequired' => $retryScope === null || isset($retryScope['folder_tree']) || (bool) config('migrator.preflight_required', true),
            'preflight' => $preflight,
            'destinations' => TestJobScope::destinations(),
            'savedDestinations' => $this->savedDestinations(),
            'folders' => $folders === null ? null : SourceFolders::tree($folders),
            'selectableFolderNames' => array_values(array_unique(array_column(array_filter($folders ?? [],
                fn (array $folder) => $folder['selectable'] && SourceFolders::validName($folder['name'])), 'name'))),
        ], headers: ['Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store']);
    }

    public function newInvitation(Request $request): Response
    {
        $this->authorize($request);

        return response()->view('operator-create', [
            'enabled' => \App\Support\SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual',
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual', 409);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'provider' => ['sometimes', 'string', Rule::in(['google', 'imap'])],
        ]);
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
            ->first(['id', 'name', 'status', 'archived_at']);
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
        $retryScope = \App\Support\MigrationRetry::scope($id);
        if ($retryScope !== null) {
            abort_unless(SourceConnection::matchesScope($connection, $retryScope), 409, 'Reconnect the original source mailbox.');
            $account = ($retryScope['managed_destination'] ?? false)
                ? $this->savedDestinations()->first(fn ($candidate) => $candidate->host === $retryScope['destination_host'] && $candidate->login === $retryScope['destination'])
                : null;
            $request->merge([
                'folders' => $retryScope['folders'],
                'destination' => ($retryScope['managed_destination'] ?? false) ? ($account ? 'saved:'.$account->id : 'new') : $retryScope['destination'],
                'host' => $retryScope['destination_host'], 'login' => $retryScope['destination'],
                'save_destination' => false,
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
        $destinationRules = $adding ? MigrationDestination::rules() : [];
        $input = $request->validate([
            'destination' => ['required', 'string', Rule::in(['new', ...array_keys($destinations), ...$saved->keys()->all()])],
            'save_destination' => ['sometimes', 'boolean'],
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
        $account = $saved->get($input['destination']);
        $managed = $adding || $account !== null;
        $scope = SourceConnection::scope($connection) + [
            'destination' => $adding ? $input['login'] : ($account->login ?? $input['destination']),
            'destination_host' => $adding ? strtolower($input['host']) : ($account->host ?? $destinations[$input['destination']]),
            'folders' => $input['folders'],
            ...$controls,
        ];
        if ($retryScope !== null) {
            $scope += array_intersect_key($retryScope, array_flip(['folder_tree', 'resolved_folder_plan']));
        } elseif (isset($input['folder_overrides']) || isset($input['destination_root'])) {
            if (! empty($scope['folder_mapping'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['folder_overrides' => 'Use the folder picker to submit mappings for this migration.']);
            }
            $scope['folder_tree'] = \App\Support\FolderPlan::fromEditor($input['destination_root'] ?? null,
                $input['folder_overrides'] ?? '[]', $input['folders']);
        }
        if (($scope['source_host'] ?? null) === $scope['destination_host']
            && (SourceConnection::isImap($connection) ? $scope['destination'] === $scope['source']
                : SourceMailbox::matches($scope['source'], $scope['destination']))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['destination' => 'Choose a different destination mailbox. The source and destination are the same account.']);
        }
        $encrypted = null;
        if ($managed) {
            $scope['managed_destination'] = true;
            $encrypted = $adding ? Crypt::encryptString($input['password'])
                : DB::table('saved_destinations')->where('id', $account->id)->value('encrypted_password');
            abort_if($encrypted === null, 409, 'This saved destination is unavailable.');
        }
        $save = $adding && ($input['save_destination'] ?? false);
        $preflight = isset($scope['folder_tree']) || (bool) config('migrator.preflight_required', true);
        DB::transaction(function () use ($id, $connection, $scope, $encrypted, $save, $preflight): void {
            $now = now();
            $updated = $this->readyToStart($id, $now)
                ->where('google_token', $connection->google_token)->where('imap_password', $connection->imap_password)->where('google_connection_id', $connection->google_connection_id)
                ->where('source_folders', $connection->source_folders)
                ->update([
                    'test_job_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
                    'destination_password' => $encrypted,
                    'status' => $preflight ? 'preflight_requested' : 'test_requested',
                    'approved_preflight_id' => null,
                    'queued_at' => $now,
                    'updated_at' => $now,
                ]);
            abort_unless($updated === 1, 409, 'This request needs a fresh source connection or has already started.');
            if ($save) {
                MigrationDestination::save($scope['destination_host'], $scope['destination'], $encrypted);
            }
        });
        $request->session()->flash('operator_notice', $preflight ? 'Preflight queued. No messages will be copied until you review the results and approve the migration.' : ($retryScope !== null ? 'Migration queued to resume with the original destination and folders.' : 'Migration queued. The worker will pick it up shortly.'));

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

    public function retryWithConnection(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->where('start_policy', 'manual')->whereNull('archived_at')->whereIn('status', ['test_failed', 'preflight_failed'])
            ->where('expires_at', '>', now())->first();
        abort_unless($job !== null, 409, 'This migration has changed. Reopen its details before retrying.');
        abort_unless(SourceConnection::usable($job), 409, 'Ask the recipient to reconnect '.SourceConnection::label($job).' before retrying.');
        try {
            $connection = app(SourceConnection::class)->fresh($id);
        } catch (TokenRefreshFailure $error) {
            $request->session()->flash('operator_notice', $error->permanent
                ? 'The saved '.SourceConnection::label($job).' connection is no longer valid. Ask the recipient to reopen their invitation and reconnect.'
                : SourceConnection::label($job).' could not be reached. Try again shortly; the recipient does not need to reconnect.');
            return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
        }
        $updated = DB::table('migration_requests')->where('id', $id)->where('status', $job->status)
            ->whereNull('archived_at')
            ->where('google_connection_id', $connection->google_connection_id)->where('google_token', $connection->google_token)->where('imap_password', $connection->imap_password)
            ->where('expires_at', '>', now())->update([
                'status' => 'awaiting_start', 'approved_preflight_id' => null, 'queued_at' => null,
                'source_folders' => null, 'destination_password' => null, 'test_failure_reason' => null,
                'test_messages_copied' => null, 'test_messages_skipped' => null, 'test_rerun_copied' => null, 'updated_at' => now(),
            ]);
        abort_unless($updated === 1, 409, 'The connection changed. Reopen migration details.');
        $request->session()->flash('operator_notice', 'The existing '.SourceConnection::label($job).' connection is ready. Review the saved scope and run preflight; no recipient action is needed.');
        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function requestFreshAuthorization(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(\App\Support\SupportedSourceProviders::labels() !== [] && config('migrator.start_policy') === 'manual', 409);

        $now = now();
        $updated = DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')->whereNull('archived_at')
            ->whereIn('status', ['test_failed', 'preflight_failed', 'cancelled'])->where('expires_at', '>', $now)
            ->update(SourceConnection::clear() + [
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

    private function savedDestinations(): \Illuminate\Support\Collection
    {
        return DB::table('saved_destinations')->orderBy('host')->orderBy('login')->get(['id', 'host', 'login']);
    }

    private function authorize(Request $request): void
    {
        \App\Support\OperatorAccess::authorize($request);
    }
}
