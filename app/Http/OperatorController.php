<?php

namespace App\Http;

use App\Support\GoogleImapFolders;
use App\Support\MigrationDestination;
use App\Support\SourceFolders;
use App\Support\SourceMailbox;
use App\Support\GoogleCredentials;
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

        return response()->view('operator', [
            'jobs' => DB::table('migration_requests')->where('google_oauth', true)
                ->latest('created_at')->limit(30)->select([
                    'id', 'name', 'status', 'expires_at', 'google_token_expires_at', 'google_authorized_email', 'expected_source_email', 'google_refresh_token_expires_at',
                    'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied', 'test_failure_reason',
                ])->selectRaw('operator_invitation_token IS NOT NULL AS has_operator_links')
                ->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->get(),
            'enabled' => GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual',
        ], headers: [
            'Content-Security-Policy' => self::POLICY,
        ]);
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
                'id', 'name', 'status', 'start_policy', 'expires_at', 'google_authorized_email',
                'google_token_expires_at', 'test_job_scope', 'test_failure_reason', 'expected_source_email',
                'test_messages_copied', 'test_messages_skipped', 'test_rerun_copied', 'google_refresh_token_expires_at',
            ])->selectRaw('google_refresh_token IS NOT NULL AS google_can_refresh')->first();
        abort_if($job === null, 404);

        $retryScope = \App\Support\MigrationRetry::scope($id);
        $active = Carbon::parse($job->expires_at)->isFuture();
        $fresh = GoogleCredentials::usable($job);
        $enabled = config('migrator.start_policy') === 'manual' && $job->start_policy === 'manual';
        $sourceApproved = SourceMailbox::valid($job->expected_source_email)
            && SourceMailbox::matches($job->expected_source_email, $job->google_authorized_email);
        $folders = null;
        $sourceReviewToken = null;
        $credentialError = null;
        if ($active && $fresh && $enabled && $sourceApproved && $job->status === 'awaiting_start') {
            try {
                $connection = app(GoogleCredentials::class)->fresh($id);
                $eligible = $this->readyToStart($id, now());
                if ($connection->google_authorized_email === $job->google_authorized_email) {
                    $sourceReviewToken = SourceMailbox::reviewToken($id, $connection);
                    $folders = $this->discoverFolders($eligible, $connection, $imap, $request->boolean('refresh_folders'));
                }
            } catch (TokenRefreshFailure $error) {
                $fresh = ! $error->permanent;
                $credentialError = $error->permanent
                    ? 'Google authorization needs to be renewed. Ask the recipient to reconnect.'
                    : 'Google authorization could not be renewed right now. Refresh setup to try again.';
            }
        }

        return response()->view('operator-setup', [
            'progress' => \App\Support\MigrationProgress::forRequest($id),
            'attempts' => DB::table('migration_attempts')->where('request_id', $id)->orderByDesc('started_at')->get(),
            'job' => $job,
            'retryScope' => $retryScope,
            'scope' => $retryScope ?? TestJobScope::decode($job->test_job_scope),
            'active' => $active,
            'fresh' => $fresh,
            'enabled' => $enabled,
            'sourceApproved' => $sourceApproved,
            'sourceReviewToken' => $sourceReviewToken,
            'credentialError' => $credentialError,
            'destinations' => TestJobScope::destinations(),
            'savedDestinations' => $this->savedDestinations(),
            'folders' => $folders === null ? null : SourceFolders::tree($folders),
        ], headers: ['Content-Security-Policy' => self::POLICY, 'Cache-Control' => 'no-store']);
    }

    public function newInvitation(Request $request): Response
    {
        $this->authorize($request);

        return response()->view('operator-create', [
            'enabled' => GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual',
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual', 409);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'provider' => ['sometimes', 'string', Rule::in(['google'])],
        ]);
        $invite = TestInvitation::issue('manual', true, $input['name']);

        return new RedirectResponse(route('operator.links', ['id' => $invite['id']], false), 303);
    }

    public function links(Request $request, string $id): Response
    {
        $this->authorize($request);
        $job = DB::table('migration_requests')->where('id', $id)->where('google_oauth', true)
            ->where('expires_at', '>', now())->whereNotNull('operator_invitation_token')
            ->first(['name', 'operator_invitation_token', 'expected_source_email', 'google_authorized_email']);
        abort_if($job === null, 404);
        $token = Crypt::decryptString($job->operator_invitation_token);
        $origin = rtrim(config('app.url'), '/');

        return response()->view('operator-invite', [
            'name' => $job->name,
            'sourceEmail' => $job->google_authorized_email,
            'invite' => $origin.route('invite', ['token' => $token], false),
            'embed' => $origin.route('invite.embed', ['token' => $token], false),
        ], headers: [
            'Content-Security-Policy' => self::POLICY,
        ]);
    }

    public function start(Request $request, string $id, GoogleImapFolders $imap): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(config('migrator.start_policy') === 'manual', 409);
        $now = now();
        $eligible = $this->readyToStart($id, $now);
        $connection = $eligible->first(['google_authorized_email', 'google_token', 'source_folders', 'google_connection_id']);
        $source = $connection->google_authorized_email ?? null;
        abort_unless($source !== null, 409, 'This request needs fresh Google consent or has already started.');
        $review = $request->input('source_review_token');
        abort_unless(is_string($review) && hash_equals(SourceMailbox::reviewToken($id, $connection), $review),
            409, 'The mailbox connection changed. Reopen setup and review the connected mailbox before starting.');
        abort_unless(SourceMailbox::valid($source), 409, 'Reconnect the source mailbox before continuing.');
        try {
            $connection = app(GoogleCredentials::class)->fresh($id);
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
            abort_unless(SourceMailbox::matches($source, $retryScope['source']), 409, 'Reconnect the original source mailbox.');
            $account = ($retryScope['managed_destination'] ?? false)
                ? $this->savedDestinations()->first(fn ($candidate) => $candidate->host === $retryScope['destination_host'] && $candidate->login === $retryScope['destination'])
                : null;
            $request->merge([
                'folders' => $retryScope['folders'],
                'destination' => ($retryScope['managed_destination'] ?? false) ? ($account ? 'saved:'.$account->id : 'new') : $retryScope['destination'],
                'host' => $retryScope['destination_host'], 'login' => $retryScope['destination'],
                'save_destination' => false,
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
                    $fail('Choose a selectable folder from the connected Google mailbox.');
                }
            }],
        ] + $destinationRules);
        $account = $saved->get($input['destination']);
        $managed = $adding || $account !== null;
        $scope = [
            'source' => $source,
            'destination' => $adding ? $input['login'] : ($account->login ?? $input['destination']),
            'destination_host' => $adding ? strtolower($input['host']) : ($account->host ?? $destinations[$input['destination']]),
            'folders' => $input['folders'],
        ];
        $encrypted = null;
        if ($managed) {
            $scope['managed_destination'] = true;
            $encrypted = $adding ? Crypt::encryptString($input['password'])
                : DB::table('saved_destinations')->where('id', $account->id)->value('encrypted_password');
            abort_if($encrypted === null, 409, 'This saved destination is unavailable.');
        }
        $save = $adding && ($input['save_destination'] ?? false);
        DB::transaction(function () use ($id, $connection, $scope, $encrypted, $save): void {
            $now = now();
            $updated = $this->readyToStart($id, $now)
                ->where('google_token', $connection->google_token)->where('google_connection_id', $connection->google_connection_id)
                ->where('source_folders', $connection->source_folders)
                ->update([
                    'test_job_scope' => json_encode($scope, JSON_THROW_ON_ERROR),
                    'destination_password' => $encrypted,
                    'status' => 'test_requested',
                    'queued_at' => $now,
                    'updated_at' => $now,
                ]);
            abort_unless($updated === 1, 409, 'This request needs fresh Google consent or has already started.');
            if ($save) {
                MigrationDestination::save($scope['destination_host'], $scope['destination'], $encrypted);
            }
        });
        $request->session()->flash('operator_notice', $retryScope !== null ? 'Migration queued to resume with the original destination and folders.' : 'Migration queued. The worker will pick it up shortly.');

        return new RedirectResponse(route('operator.setup', ['id' => $id], false), 303);
    }

    public function requestFreshAuthorization(Request $request, string $id): RedirectResponse
    {
        $this->authorize($request);
        abort_unless(GoogleConsentController::enabled() && config('migrator.start_policy') === 'manual', 409);

        $now = now();
        $updated = DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')
            ->where('status', 'test_failed')->where('expires_at', '>', $now)
            ->update(GoogleCredentials::clear() + [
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
        $request->session()->flash('operator_notice', 'The invitation is ready for fresh Google authorization. Use the existing link, then start the migration manually.');

        return new RedirectResponse(route('operator.index', absolute: false), 303);
    }

    private function readyToStart(string $id, Carbon $now): Builder
    {
        return GoogleCredentials::whereUsable(DB::table('migration_requests')->where('id', $id)
            ->where('google_oauth', true)->where('start_policy', 'manual')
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
            $folders = $imap->discover($connection->google_authorized_email, Crypt::decryptString($connection->google_token));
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
