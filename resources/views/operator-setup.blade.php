@extends('operator-layout')
@section('title', 'Migration details')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow migration-detail-flow">
    <div class="page-heading">
        <div>
            <div class="migration-title-row" data-migration-actions>
                <h1>{{ $job->name ?: 'Unnamed migration' }}</h1>
                @include('migration-actions-menu')
            </div>
            <p>Follow the connection, setup, checks, and transfer for this migration.</p>
        </div>
    </div>
    @if (session('operator_notice'))
        <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
    @endif
    @include('migration-stages')
    <section class="operator-card form-card" aria-labelledby="setup-heading" data-migration-status data-state="{{ $job->status }}">
        @php
            [$statusLabel, $statusTone] = \App\Support\MigrationPresentation::status($job);
            $mailboxesAvailable ??= true;
            $destinationDraft ??= null;
            $destinationOAuth ??= false;
            $draftUsable ??= false;
            $operatorSource = (bool) ($job->operator_source ?? false);
            $showTransferTracker = ! $job->archived_at && in_array($job->status, ['test_requested', 'test_running', 'test_succeeded'], true);
        @endphp
        <div class="detail-card-heading"><h2 id="setup-heading">{{ match (true) { str_starts_with($job->status, 'preflight_') => 'Preflight review', in_array($job->status, ['test_requested', 'test_running', 'verify_requested', 'verify_running', 'test_succeeded', 'test_failed', 'pause_requested', 'paused', 'cancel_requested', 'cancelled'], true) => 'Transfer & results', default => 'Migration setup' } }}</h2><x-migration-status-pill :tone="$statusTone" :label="$statusLabel" /></div>
        @include('migration-progress')
        @if ($job->archived_at)
            <p class="notice notice-action" role="status">Archived {{ $job->archived_at }} UTC. This migration is read-only. Its status remains {{ $statusLabel }}.</p>
        @endif
        @if ($credentialError)<p class="notice notice-action" role="alert">{{ $credentialError }}</p>@endif
        @php
            $showConnectionRecovery = $mailboxesAvailable && $enabled && $active && ! $job->archived_at
                && (in_array($job->status, ['preflight_failed', 'test_failed'], true) || ($job->status === 'awaiting_start' && $scope !== null));
            $canReconnectSource = $mailboxesAvailable && ($operatorSource || ($job->source_provider === 'imap' && $job->imap_host && $job->imap_login));
            $showPreflight = in_array($job->status, ['preflight_requested', 'preflight_running', 'preflight_ready', 'preflight_failed'], true);
            $showSetupPanels = $job->status === 'awaiting_start' && ! $job->archived_at && $active
                && $fresh && $sourceApproved && $enabled && $retryScope === null && ! empty($selectableFolderNames);
        @endphp
        @if (($showPreflight || $showTransferTracker) && $scope !== null)
            <x-migration-panel-section title="Mailboxes and selected folders" class="preflight-scope">
                <x-slot:summary>{{ count($scope['folders']) }} selected</x-slot:summary>
                @include('migration-source-summary')
                <p><strong>Migration destination:</strong> {{ $scope['destination'] }} · {{ $scope['destination_host'] }}</p>
                <p><strong>Saved folders:</strong> {{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $scope['folders'])) }}</p>
                @include('copy-controls-summary', ['copyScope' => $scope])
            </x-migration-panel-section>
        @elseif (! $showSetupPanels)
            @include('migration-source-summary')
        @endif
        @if (! $showPreflight && ! $showTransferTracker && $scope !== null && $job->status !== 'awaiting_start')
            <div class="scope-summary">
                <p><strong>Migration destination:</strong> {{ $scope['destination'] }} · {{ $scope['destination_host'] }}</p>
                <p><strong>Saved folders:</strong> {{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $scope['folders'])) }}</p>
                @include('copy-controls-summary', ['copyScope' => $scope])
            </div>
        @endif
        @if ($job->archived_at)
            <p>Restore this migration to make its controls available again.</p>
        @elseif ($job->status === 'pause_requested')
            <h3>Pausing migration</h3>
            <p>Waiting for the active transfer and temporary credentials to be cleaned up. Resume will be available when stopping finishes.</p>
        @elseif ($job->status === 'paused')
            <h3>Migration paused</h3>
            <p>Messages already copied remain on the destination. Resume will review the saved destination and folders and run the required checks before copying continues.</p>
            @if ($active && $enabled)
                <form method="post" action="{{ route('operator.resume', ['id' => $job->id], false) }}">
                    @csrf
                    <button type="submit">Resume migration</button>
                </form>
            @endif
        @elseif ($job->status === 'cancel_requested')
            <h3>Stopping migration</h3>
            <p>The operator requested cancellation. Waiting for confirmed worker and credential cleanup. Resume is unavailable until stopping finishes.</p>
        @elseif ($job->status === 'cancelled')
            <h3>Migration cancelled</h3>
            <p>The worker has stopped. Messages already copied remain on the destination.</p>
            <p>To resume, request a new source connection, review the original scope, run preflight and approve again.</p>
        @elseif (! $active && $job->status !== 'test_succeeded')
            <p>This invitation has expired or been revoked.</p>
        @elseif ($job->status === 'awaiting_authorization')
            <p>Waiting for the recipient to connect their source mailbox.</p>
        @elseif ($job->status === 'awaiting_start' && ! $fresh)
            @if ($canReconnectSource && ! $showConnectionRecovery)
                <p>Reconnect required.</p>
                <a href="{{ route('operator.mailbox.source', ['id' => $job->id], false) }}">Reconnect source mailbox</a>
            @elseif (! $showConnectionRecovery)
                <p>Ask the recipient to reopen their invitation and reconnect the source mailbox before starting.</p>
            @endif
        @elseif ($job->status === 'awaiting_start' && ! $sourceApproved)
            <p>Reconnect the source mailbox before continuing.</p>
        @elseif ($job->status === 'awaiting_start' && ! $enabled)
            <p>Manual start is unavailable.</p>
        @elseif ($showPreflight)
            @if ($enabled && in_array($job->status, ['preflight_requested', 'preflight_running'], true))
                <form class="preflight-setup-actions" method="post" action="{{ route('operator.preflight.auto-start', ['id' => $job->id], false) }}">
                    @csrf
                    <p>Auto-start is <strong>{{ $job->auto_start_after_preflight ? 'on' : 'off' }}</strong>.
                        {{ $job->auto_start_after_preflight ? 'The migration will start if preflight passes.' : 'You can review the results before starting the migration.' }}</p>
                    <button class="button button-secondary" type="submit" name="auto_start_after_preflight" value="{{ $job->auto_start_after_preflight ? '0' : '1' }}">
                        {{ $job->auto_start_after_preflight ? 'Turn off auto-start' : 'Turn on auto-start' }}
                    </button>
                </form>
            @endif
            @if ($job->status === 'preflight_ready' && $preflight)
                <h3>Preflight results</h3>
                <p><strong>Estimated new messages:</strong> {{ number_format($preflight->messages_total) }}</p>
                @php
                    $checkedLimits = json_decode($preflight->limits, true, flags: JSON_THROW_ON_ERROR);
                    $resolvedPlan = \App\Support\TestJobScope::decode($preflight->scope)['resolved_folder_plan'] ?? null;
                @endphp
                <p><strong>Transfer cap:</strong> {{ number_format($checkedLimits['max_bytes'] / 1048576, 1) }} MiB</p>
                <p><strong>Copy runtime cap:</strong> {{ $copyLimits ? number_format($copyLimits['max_seconds'] / 60, 1).' minutes' : 'Reconnect to calculate the current limit' }}</p>
                <p><strong>Token renewal:</strong> {{ $job->source_provider === 'imap' ? 'Not needed for this password connection' : ($checkedLimits['renewable'] ? 'Available' : 'Unavailable; reconnect the source for longer migrations') }}</p>
                @if ($destinationOAuth)
                    <p><strong>Destination OAuth renewal:</strong> {{ ($checkedLimits['destination_renewable'] ?? false) ? 'Available' : 'Unavailable' }}</p>
                @endif
                <p>Checked {{ $preflight->finished_at }} UTC · Valid until {{ $preflight->valid_until }} UTC</p>
                <p>New mail may change the estimate. Destination storage quota has not been checked.</p>
                @if ($resolvedPlan)
                    <details class="preflight-folder-plan" open>
                        <summary>Resolved destination folders ({{ count($resolvedPlan['paths']) }})</summary>
                        <p class="field-hint">Existing folders receive the copied messages. The dry run checks paths and estimates message counts. Folder creation and write permissions are checked when copying.</p>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th scope="col">Source folder</th><th scope="col">Destination folder</th><th scope="col">Destination</th></tr></thead>
                                <tbody>
                                    @foreach ($resolvedPlan['paths'] as $path)
                                        <tr>
                                            <td>{{ \App\Support\SourceFolders::displayName($path['source']) }}</td>
                                            <td>{{ \App\Support\SourceFolders::displayName($path['target']) }}</td>
                                            <td>{{ $path['exists'] ? 'Existing folder' : 'To be created' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
                @if ($preflightCurrent)
                    <form method="post" action="{{ route('operator.preflight.approve', ['id' => $job->id], false) }}">
                        @csrf
                        <input type="hidden" name="preflight_id" value="{{ $preflight->id }}">
                        <p>Review the source, destination, folders and limits before approving the copy.</p>
                        <button type="submit">{{ $retryScope !== null ? 'Resume migration' : 'Start migration' }}</button>
                    </form>
                @else
                    <p role="alert">This preflight is no longer current. Run preflight again before starting.</p>
                @endif
            @endif
            @if (in_array($job->status, ['preflight_requested', 'preflight_ready', 'preflight_failed'], true))
                <form class="preflight-setup-actions" method="post" action="{{ route('operator.preflight.reset', ['id' => $job->id], false) }}">
                    @csrf
                    <button class="button button-secondary" type="submit">{{ $job->status === 'preflight_requested'
                        ? 'Leave queue and edit setup' : ($job->status === 'preflight_failed' ? ($retryScope !== null ? 'Review original setup' : 'Edit migration setup') : 'Review setup and repeat preflight') }}</button>
                </form>
            @endif
        @elseif ($job->status === 'awaiting_start' && $retryScope !== null)
            @php
                $resumeAccount = ($retryScope['managed_destination'] ?? false) ? $savedDestinations->first(
                    fn ($account) => ! ($account->reconnect ?? false) && \App\Support\MailboxConnection::matchesDestination($account, $retryScope)
                ) : null;
                $resumeDraft = $draftUsable && \App\Support\MailboxConnection::matchesDestination($destinationDraft, $retryScope);
                $resumeOAuth = ($retryScope['destination_provider'] ?? 'imap') !== 'imap';
                $resumeNeedsOAuth = $resumeOAuth && ! $resumeDraft && ! $resumeAccount;
            @endphp
            <h3>Resume migration</h3>
            <p>The original destination and folders are saved. Already-copied messages will be checked and skipped.</p>
            <p><strong>Destination:</strong> {{ $retryScope['destination'] }} · {{ $retryScope['destination_host'] }}</p>
            <p><strong>Folders:</strong> {{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $retryScope['folders'])) }}</p>
            @include('copy-controls-summary', ['copyScope' => $retryScope])
            @error('destination')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            @if ($resumeNeedsOAuth)
                <p>Reconnect required.</p>
            @else
            <form method="post" action="{{ route('operator.start', ['id' => $job->id], false) }}">
                @csrf
                <input type="hidden" name="source_review_token" value="{{ $sourceReviewToken }}">
                @if (($retryScope['managed_destination'] ?? false) && ! $resumeAccount && ! $resumeDraft)
                    <div class="form-field">
                        <label for="resume-password">Destination password</label>
                        <input id="resume-password" type="password" name="password" required autocomplete="off">
                        <p class="field-hint">This password was used once and cleared after the previous attempt. Enter it again to resume.</p>
                        @error('password')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endif
                @foreach ($errors->get('folders.*') as $messages)
                    @foreach ($messages as $message)<p class="field-error" role="alert">{{ $message }}</p>@endforeach
                @endforeach
                @if ($folders === null)
                    <p role="alert">Could not check the original source folders. Refresh setup to try again.</p>
                @else
                    @if ($preflightRequired)
                        <label><input type="checkbox" name="auto_start_after_preflight" value="1" @checked(old('auto_start_after_preflight'))> Start migration automatically after a successful preflight</label>
                    @endif
                    <button type="submit">{{ $preflightRequired ? 'Run preflight to resume' : 'Resume migration' }}</button>
                @endif
            </form>
            @endif
        @elseif ($job->status === 'awaiting_start')
            @unless ($showSetupPanels)
                @if ($folders === null)
                    <p role="alert">Could not list folders from the connected source mailbox. Refresh the list to try again.</p>
                @else
                    <p>No selectable folders are visible over IMAP. Check the source account’s IMAP settings, then refresh the list.</p>
                @endif
                <p><a href="{{ route('operator.setup', ['id' => $job->id, 'refresh_folders' => 1], false) }}">Refresh source folders</a></p>
                @if ($canReconnectSource && ! $showConnectionRecovery)
                    <p><a href="{{ route('operator.mailbox.source', ['id' => $job->id], false) }}">Reconnect source mailbox</a></p>
                @endif
            @else
                @php
                    $tooManyFolders = count($selectableFolderNames) > \App\Support\SourceFolders::MAX_SELECTION;
                    $defaultFolders = $scope['folders'] ?? ($tooManyFolders ? [] : $selectableFolderNames);
                    $submittedFolders = old('folders', session()->hasOldInput('folder_overrides') ? [] : $defaultFolders);
                    $selectedFolders = array_values(array_intersect($selectableFolderNames,
                        array_filter((array) $submittedFolders, 'is_string')));
                    $folderErrors = array_unique(array_merge($errors->get('folders'), ...array_values($errors->get('folders.*'))));
                    $foldersOpen = $folderErrors !== [] || $errors->hasAny(['destination_root', 'folder_overrides'])
                        || ($tooManyFolders && $selectedFolders === []);
                    $copyControlsOpen = $errors->hasAny(['date_from', 'date_through', 'gmail_labels']);
                    $overrides = $scope['folder_tree']['overrides'] ?? [];
                    if (! isset($scope['folder_tree'])) {
                        foreach ($scope['folder_mapping'] ?? [] as $source => $target) {
                            $overrides[] = ['source' => (string) $source, 'path' => $target, 'exact' => true];
                        }
                    }
                    $oldOverrides = old('folder_overrides');
                    if (is_string($oldOverrides)) {
                        $decoded = json_decode($oldOverrides, true, 8);
                        if (is_array($decoded)) {
                            $overrides = array_values(array_filter($decoded, fn ($row) => is_array($row)
                                && is_string($row['source'] ?? null) && is_string($row['path'] ?? null) && is_bool($row['exact'] ?? null)));
                        }
                    }
                    $overridesBySource = array_column($overrides, null, 'source');
                    $destinationRoot = old('destination_root', $scope['folder_tree']['root'] ?? '');
                    $managedScope = ($scope['managed_destination'] ?? false) === true;
                    $previousAccount = $managedScope ? $savedDestinations->first(
                        fn ($account) => ! ($account->reconnect ?? false) && \App\Support\MailboxConnection::matchesDestination($account, $scope)
                    ) : null;
                    $selectedDestination = old('destination', $draftUsable ? 'connected:'.$destinationDraft->id : ($managedScope
                        ? ($previousAccount ? 'saved:'.$previousAccount->id : ($mailboxesAvailable ? '' : 'new'))
                        : ($scope['destination'] ?? '')));
                @endphp
                <form class="migration-setup-form" method="post" action="{{ route('operator.start', ['id' => $job->id], false) }}">
                    @csrf
                    <input type="hidden" name="source_review_token" value="{{ $sourceReviewToken }}">
                    <div class="notice notice-action folder-conflict-notice" data-folder-conflict-notice hidden>
                        <p role="status"><strong data-folder-conflict-count></strong> The copy can start only if preflight confirms that every selected folder has a unique destination.</p>
                        <p>Deselect one of the conflicting folders or give it a different destination.</p>
                        <button class="notice-action-link" type="button" data-review-folder-conflict>Review folder conflicts</button>
                    </div>
                    <x-migration-panel-section title="Source and destination" id="setup-mailboxes" :open="true">
                        @include('migration-source-summary')
                        <div class="form-field">
                            <label for="destination">Destination mailbox</label>
                            <select id="destination" name="destination" required>
                                <option value="">Choose a destination</option>
                                @if ($savedDestinations->isNotEmpty())
                                    <optgroup label="Saved mailboxes">
                                        @foreach ($savedDestinations as $account)
                                            <option value="saved:{{ $account->id }}" @disabled($account->reconnect ?? false) @selected($selectedDestination === 'saved:'.$account->id)>{{ $account->login }} · {{ $account->host }}{{ ($account->security ?? 'tls') === 'starttls' ? ' · STARTTLS' : '' }}{{ ($account->provider ?? 'imap') !== 'imap' ? ' · '.$account->label : '' }}{{ ($account->reconnect ?? false) ? ' · Reconnect required' : '' }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                                @if ($destinations !== [])
                                    <optgroup label="VM-configured destinations">
                                        @foreach ($destinations as $email => $host)
                                            <option value="{{ $email }}" @selected($selectedDestination === $email)>{{ $email }} · {{ $host }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                                @if ($destinationDraft)
                                    <option value="connected:{{ $destinationDraft->id }}" @disabled(! $draftUsable) @selected($selectedDestination === 'connected:'.$destinationDraft->id)>{{ $destinationDraft->login }} · {{ $destinationDraft->host }}{{ $draftUsable ? ' · Connected' : ' · Reconnect required' }}</option>
                                @endif
                                @unless ($mailboxesAvailable)
                                    <option value="new" @selected($selectedDestination === 'new')>Add a new destination</option>
                                @endunless
                            </select>
                            @error('destination')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                            @if ($mailboxesAvailable)
                                <a href="{{ route('operator.mailbox.destination', ['id' => $job->id], false) }}">Connect a new destination mailbox</a>
                            @endif
                        </div>
                        @unless ($mailboxesAvailable)
                            <fieldset id="new-destination" class="form-field folder-options">
                                <legend>New destination details</legend>
                                @include('destination-fields', [
                                    'defaultHost' => $managedScope ? $scope['destination_host'] : '',
                                    'defaultLogin' => $managedScope ? $scope['destination'] : '',
                                ])
                                <label><input type="checkbox" name="save_destination" value="1" @checked(old('save_destination') === '1')> Save to Mailboxes for future migrations</label>
                            </fieldset>
                        @endunless
                    </x-migration-panel-section>
                    <x-migration-panel-section title="Folders" id="setup-folders" :open="$foldersOpen" data-folder-picker>
                        <x-slot:summary>
                            <span data-folder-heading-count role="status">{{ count($selectedFolders) }} {{ count($selectedFolders) === 1 ? 'folder' : 'folders' }} to migrate</span>
                        </x-slot:summary>
                        @if ($tooManyFolders)
                            <p class="field-hint">This mailbox has {{ number_format(count($selectableFolderNames)) }} selectable folders. Choose up to {{ \App\Support\SourceFolders::MAX_SELECTION }} for this migration.</p>
                        @endif
                        <details class="folder-root" @if ($destinationRoot || $errors->has('destination_root')) open @endif>
                            <summary>Destination root <span data-destination-root-status>{{ is_string($destinationRoot) && $destinationRoot !== '' ? $destinationRoot : 'Optional' }}</span></summary>
                            <label class="visually-hidden" for="destination-root">Destination root</label>
                            <input id="destination-root" name="destination_root" type="text" maxlength="8192" data-destination-root
                                value="{{ is_string($destinationRoot) ? $destinationRoot : '' }}" placeholder="e.g. Imported Mail">
                            <p class="field-hint">Place every selected folder under one path. Use / between folder levels.</p>
                            @error('destination_root')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        </details>
                        <noscript><p class="field-hint">Enable JavaScript to edit individual folder mappings.</p></noscript>
                        <input type="hidden" name="folder_overrides" value="{{ json_encode($overrides) }}" data-folder-overrides>
                        @error('folder_overrides')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        <div class="folder-toolbar">
                            <span class="folder-selection-count" data-folder-count>{{ count($selectedFolders) }} of {{ count($selectableFolderNames) }} folders selected</span>
                            <div class="folder-bulk-actions" role="group" aria-label="Folder selection">
                                <button class="button button-secondary" type="button" data-folder-action="all" @disabled($tooManyFolders)>Select all</button>
                                <button class="button button-secondary" type="button" data-folder-action="none">Clear</button>
                                <button class="button button-secondary" type="button" data-folder-action="invert">Invert</button>
                            </div>
                            <a href="{{ route('operator.setup', ['id' => $job->id, 'refresh_folders' => 1], false) }}">Refresh folders</a>
                        </div>
                        <p class="field-hint folder-picker-hint">Selecting a parent includes its subfolders. Use the pencil to change a destination. Preflight confirms the exact paths.</p>
                        <div class="folder-search" data-folder-search-controls hidden>
                            <label class="visually-hidden" for="folder-search">Find a source folder</label>
                            <input id="folder-search" type="search" data-folder-search placeholder="Find a folder…" autocomplete="off">
                            <button class="button button-secondary" type="button" data-folder-search-clear hidden>Clear search</button>
                        </div>
                        <p class="field-hint folder-search-results" data-folder-search-results role="status" hidden></p>
                        <div class="folder-checklist" role="region" aria-label="Source folder checklist" tabindex="0">
                            @include('source-folder-tree', ['nodes' => $folders])
                        </div>
                        @foreach ($folderErrors as $message)
                            <p class="field-error" role="alert">{{ $message }}</p>
                        @endforeach
                    </x-migration-panel-section>
                    <x-migration-panel-section title="Copy controls" id="setup-copy-controls" :open="$copyControlsOpen">
                        <p class="field-hint">Dates use the message’s IMAP internal date. Both dates are inclusive; leave either blank for no limit.</p>
                        <label for="date-from">From date</label>
                        <input id="date-from" type="date" name="date_from" value="{{ old('date_from', $scope['date_from'] ?? '') }}">
                        @error('date_from')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        <label for="date-through">Through date</label>
                        <input id="date-through" type="date" name="date_through" value="{{ old('date_through', $scope['date_through'] ?? '') }}">
                        @error('date_through')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        @if (($job->source_provider ?? 'google') === 'google')
                            <label for="gmail-labels">Gmail labels</label>
                            <select id="gmail-labels" name="gmail_labels">
                                <option value="folders" @selected(old('gmail_labels', $scope['gmail_labels'] ?? 'folders') === 'folders')>Copy each selected label as a folder</option>
                                <option value="skip_duplicates" @selected(old('gmail_labels', $scope['gmail_labels'] ?? 'folders') === 'skip_duplicates')>Copy messages once across selected labels</option>
                            </select>
                            <p class="field-hint">Gmail exposes labels as IMAP folders. The second option skips a message after it was copied from an earlier selected label; the destination will not retain every label for that message.</p>
                            @error('gmail_labels')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        @endif
                    </x-migration-panel-section>
                    <p class="field-hint">Review the connected source mailbox, destination, and selected folders before starting. Your approval applies to this connection; reconnecting requires a new review.</p>
                    @if ($preflightRequired)
                        <label><input type="checkbox" name="auto_start_after_preflight" value="1" @checked(old('auto_start_after_preflight'))> Start migration automatically after a successful preflight</label>
                    @endif
                    <div class="form-actions"><button type="submit">{{ $preflightRequired ? 'Run preflight' : 'Start migration' }}</button></div>
                </form>
            @endunless
        @elseif (! $showTransferTracker && ! in_array($job->status, ['verify_requested', 'verify_running'], true))
            <p>{{ match ($job->status) {
                'test_failed' => 'Migration needs review',
                default => 'Pending',
            } }}</p>
        @endif
        @if (! $job->archived_at && in_array($job->status, ['test_requested', 'test_running'], true))
            <form method="post" action="{{ route('operator.pause', ['id' => $job->id], false) }}">
                @csrf
                <p>Pause stops the transfer and keeps the migration’s saved scope. Resume requires a connection and fresh checks before copying continues.</p>
                <button class="button button-secondary" type="submit">Pause migration</button>
            </form>
        @endif
        @if (! $job->archived_at && in_array($job->status, [...\App\Support\MigrationCancellation::QUEUED, ...\App\Support\MigrationCancellation::RUNNING, 'pause_requested'], true))
            <form class="danger-zone" method="post" action="{{ route('operator.cancel', ['id' => $job->id], false) }}">
                @csrf
                <p>Cancellation stops future work and disconnects the source mailbox. Messages already copied remain on the destination. Resuming after cancellation requires reconnecting the source mailbox.</p>
                <button class="button-danger" type="submit">Cancel {{ str_starts_with($job->status, 'preflight_') ? 'preflight' : 'migration' }}</button>
            </form>
        @endif
        @if ($job->test_rerun_copied !== null && ($progress->kind ?? null) !== 'verify')
            <p>{{ number_format($job->test_messages_copied) }} copied · {{ number_format($job->test_messages_skipped) }} skipped · {{ number_format($job->test_rerun_copied) }} copied on rerun</p>
        @endif
        @if ($showConnectionRecovery && ($canReconnectSource || $job->has_operator_links || $scope !== null))
            <div class="scope-summary">
                <h3>Mailbox connections</h3>
                <p>Reconnect either mailbox to check its login before trying again.</p>
                <div class="form-actions">
                    @if ($canReconnectSource)
                        <a class="button button-secondary" href="{{ route('operator.mailbox.source', ['id' => $job->id], false) }}">Reconnect source mailbox</a>
                    @elseif ($job->has_operator_links)
                        <a class="button button-secondary" href="{{ route('operator.links', ['id' => $job->id], false) }}" data-modal-open data-modal-title="Source invitation links">Open source invitation links</a>
                    @endif
                    @if ($scope !== null)
                        <a class="button button-secondary" href="{{ route('operator.mailbox.destination', ['id' => $job->id, 'reconnect' => 1], false) }}">Reconnect destination mailbox</a>
                    @endif
                </div>
            </div>
        @endif
        @if (($verifyScope ?? null) !== null)
            <div class="form-actions">
                @if ($verifyNeedsDestination)
                    <p>Reconnect the original destination to check for missing messages.</p>
                    @unless ($showConnectionRecovery)
                        <a href="{{ route('operator.mailbox.destination', ['id' => $job->id, 'reconnect' => 1], false) }}">Reconnect destination mailbox</a>
                    @endunless
                @else
                    <form method="post" action="{{ route('operator.verify', ['id' => $job->id], false) }}">
                        @csrf
                        @if ($verifyNeedsPassword)
                            <label for="verify-password">Original destination password</label>
                            <input id="verify-password" type="password" name="password" required autocomplete="off">
                            @error('password')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        @endif
                        @error('verification')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                        <p class="field-hint">Check the original mailboxes and folders for missing messages.</p>
                        <button type="submit">Verify only</button>
                    </form>
                @endif
            </div>
        @endif
        @if (in_array($job->status, ['test_failed', 'preflight_failed', 'cancelled'], true))
            @unless ($showPreflight || ($progress->kind ?? null) === 'verify')
                <p>{{ (\App\Support\TestFailure::tryFrom($job->test_failure_reason ?? '') ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
            @endunless
            @if (! $job->archived_at && $active && $enabled)
                @if ($fresh && $job->status !== 'cancelled')
                    <form method="post" action="{{ route('operator.retry', ['id' => $job->id], false) }}">
                        @csrf
                        <button type="submit">Review and retry</button>
                    </form>
                @elseif (! $showConnectionRecovery && $canReconnectSource)
                    <a href="{{ route('operator.mailbox.source', ['id' => $job->id], false) }}">Reconnect source mailbox</a>
                @elseif (! $showConnectionRecovery || ! $canReconnectSource)
                    <form method="post" action="{{ route('operator.reauthorize', ['id' => $job->id], false) }}">
                        @csrf
                        <button type="submit">Request fresh authorization</button>
                    </form>
                @endif
            @endif
        @endif
    </section>
    <x-migration-panel-section title="IMAP connection checks" class="migration-detail-history">
        <x-slot:summary>{{ $connectionEvents->count() }} recent</x-slot:summary>
        <p class="field-hint">Recent invitation connection attempts. Only the server, connection type and safe result are saved; passwords and server responses are never shown here.</p>
        @forelse ($connectionEvents as $event)
            <div class="connection-check">
                <p><strong>{{ $event->outcome === 'connected' ? 'Connected' : 'Failed' }}</strong> · {{ $event->created_at }} UTC</p>
                <p>{{ $event->host }} · {{ strtoupper($event->security) }} · Port {{ $event->port }}</p>
                @if ($event->outcome === 'failed')<p>{{ \App\Support\SourceConnectionDiagnostic::guidance($event->reason) }}</p>@endif
            </div>
        @empty
            <p>No IMAP connection checks have been recorded yet.</p>
        @endforelse
    </x-migration-panel-section>
    <div class="migration-detail-history" data-attempt-history>
        <x-migration-panel-section title="Attempt history">
            <x-slot:summary>{{ $attempts->count() }} recorded</x-slot:summary>
            @forelse ($attempts as $attempt)
                @php($attemptScope = \App\Support\TestJobScope::decode($attempt->scope))
                <article class="migration-history-entry">
                    <p><strong>{{ match ($attempt->kind) { 'preflight' => 'Preflight: ', 'verify' => 'Verify only: ', default => '' } }}{{ ucfirst($attempt->status) }}</strong> · Started {{ $attempt->started_at }} UTC</p>
                    @if (in_array($attempt->status, ['running', 'pausing', 'cancelling'], true) && $attempt->phase)
                        <p>Current step: {{ ['login' => 'Checking connections', 'preview' => 'Previewing migration', 'copy' => 'Copying messages', 'rerun' => 'Verifying migration', 'verify' => 'Checking for missing messages'][$attempt->phase] ?? 'Working' }}</p>
                        <p>Last activity {{ $attempt->last_heartbeat_at }} UTC · Runtime limit {{ $attempt->hard_deadline_at }} UTC</p>
                    @endif
                    @if ($attempt->finished_at)<p>Finished {{ $attempt->finished_at }} UTC</p>@endif
                    @if ($attempt->kind === 'copy' && in_array($attempt->status, ['pausing', 'paused', 'cancelling', 'cancelled'], true))
                        <p>Last reported copied: {{ number_format($attempt->messages_copied_progress) }} (partial count; final total unavailable).</p>
                    @endif
                    @if ($attemptScope)
                        <p>{{ $attemptScope['destination'] }} · {{ $attemptScope['destination_host'] }}</p>
                        <p>{{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $attemptScope['folders'])) }}</p>
                    @endif
                    @if ($attempt->failure_reason)
                        <p>{{ \App\Support\TestFailure::from($attempt->failure_reason)->guidance() }}</p>
                    @endif
                    @if ($attempt->kind === 'verify' && $attempt->messages_total !== null)
                        <p>{{ number_format($attempt->messages_total) }} missing</p>
                    @endif
                    @if ($attempt->copied !== null)
                        <p>{{ number_format($attempt->copied) }} copied · {{ number_format($attempt->skipped) }} skipped · {{ number_format($attempt->rerun_copied) }} copied on rerun</p>
                    @endif
                </article>
            @empty
                <p class="field-hint">Checks and transfer attempts will appear here once started.</p>
            @endforelse
        </x-migration-panel-section>
    </div>
    <code class="request-id">{{ $job->id }}</code>
</div>
@unless ($mailboxesAvailable)
    <script src="/operator-destination.js" defer></script>
@endunless
<script src="/source-folder-picker.js" defer></script>
@endsection
