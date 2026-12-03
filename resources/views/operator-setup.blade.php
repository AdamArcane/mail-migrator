@extends('operator-layout')
@section('title', 'Migration details')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow migration-detail-flow">
    <div class="page-heading migration-title-row" data-migration-actions>
        <h1>{{ $job->name ?: 'Unnamed migration' }}</h1>
        @include('migration-actions-menu')
    </div>
    @php
        $followUpStatus = \App\Support\MigrationPresentation::followUpStatus($job, $monitoringAttemptKind);
        [$statusLabel, $statusTone] = $followUpStatus ?? \App\Support\MigrationPresentation::status($job);
        $followUpNeedsAttention = ($followUpStatus[1] ?? null) === 'attention';
        $recoveringFollowUp = $job->status === 'awaiting_start'
            && in_array($job->monitoring_status, \App\Support\MigrationMonitoring::NEEDS_ATTENTION, true);
        $canRecover = $enabled && $active && ! $job->archived_at;
        $canReconnectSource = $mailboxesAvailable && ($job->operator_source || ($job->source_provider === 'imap' && $job->imap_host && $job->imap_login));
        $showPreflight = str_starts_with($job->status, 'preflight_');
        $showTransferTracker = ! $job->archived_at && in_array($job->status, ['test_requested', 'test_running', 'test_succeeded'], true);
        $showSetupPanels = $job->status === 'awaiting_start' && $canRecover
            && $fresh && $sourceApproved && $retryScope === null && ! empty($selectableFolderNames);
        $needsSource = ! $fresh || ! $sourceApproved || ! $retrySourceMatches || $errors->has('retry_source');
        $showRecovery = in_array($job->status, ['test_failed', 'preflight_failed', 'cancelled'], true)
            || ($job->status === 'awaiting_start' && ($retryScope !== null || $needsSource));
        $showSourceOption = $showRecovery && $canRecover && $canReconnectSource && ! $needsSource && ! $recoveringFollowUp;
        $showDestinationOption = $mailboxesAvailable && isset($scope['destination'])
            && (($showRecovery && $canRecover) || ($verifyScope ?? null) !== null)
            && ! $recoveringFollowUp
            && ! ($showRecovery && ! $needsSource && ($retryNeedsDestination || $errors->has('retry_destination')));
        $showVerifyOption = ($verifyScope ?? null) !== null && ! $needsSource;
    @endphp
    <div class="migration-detail-grid {{ $showSetupPanels ? 'migration-detail-grid--setup' : '' }}" data-migration-status data-state="{{ $job->status }}:{{ $job->monitoring_status }}">
    <section class="operator-card form-card migration-main-card" aria-labelledby="setup-heading">
        <div class="detail-card-heading">
            <h2 id="setup-heading">{{ match (true) {
                $job->status === 'awaiting_authorization' => 'Source connection',
                $job->status === 'awaiting_start' && $retryScope === null && ! $needsSource => 'Migration setup',
                $job->status === 'awaiting_start' && $retryScope !== null => 'Resume migration',
                $job->status === 'awaiting_start' => 'Source connection',
                $showPreflight => 'Preflight',
                $job->status === 'paused' => 'Migration paused',
                $job->status === 'cancelled' => 'Migration cancelled',
                $followUpStatus !== null => 'Migration and follow-up',
                default => 'Transfer result',
            } }}</h2>
            <x-migration-status-pill :tone="$statusTone" :label="$statusLabel" />
        </div>
        @if (session('operator_notice'))
            <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
        @endif
        @include('migration-progress', ['showOperatorStatus' => true])
        @if ($job->monitoring_hours && $job->monitoring_status === null && in_array($job->status, ['preflight_requested', 'preflight_running', 'preflight_ready', 'test_requested', 'test_running', 'paused'], true))
            <p class="field-hint">New mail will be copied for {{ $job->monitoring_hours }} {{ $job->monitoring_hours === 1 ? 'hour' : 'hours' }} after the migration completes.</p>
        @endif
        @if ($job->archived_at)
            <p class="notice notice-action" role="status">Archived <x-display-date :value="$job->archived_at" /> · read-only</p>
        @endif
        @if ($credentialError)<p class="notice notice-action" role="alert">{{ $credentialError }}</p>@endif
        @foreach (['retry', 'retry_source', 'retry_destination', 'credits'] as $field)
            @error($field)<p class="notice notice-action" role="alert">{{ $message }}</p>@enderror
        @endforeach
        @if ($job->archived_at)
            <p>Restore this migration to make its controls available again.</p>
        @elseif ($job->status === 'pause_requested')
            <p>Waiting for the worker to stop and clear its temporary credentials.</p>
        @elseif ($job->status === 'paused')
            <p>Messages already copied remain on the destination.</p>
            @if ($active && $enabled)
                <form method="post" action="{{ route('operator.resume', ['id' => $job->id], false) }}">
                    @csrf
                    <button type="submit">Resume migration</button>
                </form>
            @endif
        @elseif ($job->status === 'cancel_requested')
            <p>Waiting for the worker to stop and clear its temporary credentials.</p>
        @elseif ($job->status === 'cancelled')
            <p>Messages already copied remain on the destination.</p>
        @elseif (! $active && $job->status !== 'test_succeeded')
            <p>This invitation has expired or been revoked.</p>
        @elseif ($job->status === 'awaiting_authorization')
            <p>Waiting for the recipient to connect their source mailbox.</p>
            @if ($job->has_operator_links)
                <a class="button" href="{{ route('operator.links', ['id' => $job->id], false) }}" data-modal-open data-modal-title="Source invitation links">Open invitation links</a>
            @endif
        @elseif ($job->status === 'awaiting_start' && ! $enabled)
            <p>Manual start is unavailable.</p>
        @elseif ($job->status === 'awaiting_start' && ($needsSource || $retryScope !== null))
            @if ($retryScope !== null && $savedRetryScope === null && ! $needsSource)
                <p>The saved scope is unavailable. Check the mailbox configuration before resuming.</p>
            @endif
        @elseif ($showPreflight)
            @if ($job->status === 'preflight_failed')
                @include('operator-migration-recovery')
            @endif
            @if ($enabled && in_array($job->status, ['preflight_requested', 'preflight_running'], true))
                <form class="preflight-setup-actions" method="post" action="{{ route('operator.preflight.auto-start', ['id' => $job->id], false) }}">
                    @csrf
                    <button class="button button-secondary" type="submit" name="auto_start_after_preflight" value="{{ $job->auto_start_after_preflight ? '0' : '1' }}">
                        {{ $job->auto_start_after_preflight ? 'Turn off auto-start' : 'Turn on auto-start' }}
                    </button>
                </form>
            @endif
            @if ($job->status === 'preflight_ready' && $preflight)
                <p class="preflight-estimate"><span>Estimated new messages</span> <strong>{{ number_format($preflight->messages_total) }}</strong></p>
                @if ($preflightCurrent && ! $hasMailboxCredit)
                    <p class="notice notice-action" role="status">A mailbox credit is required to start.
                        @if(auth()->user()?->role === 'admin')
                            <a href="{{ route('admin.billing', absolute: false) }}">Open billing</a>
                        @else
                            Ask your workspace administrator to buy credits.
                        @endif
                    </p>
                @elseif ($preflightCurrent)
                    <form method="post" action="{{ route('operator.preflight.approve', ['id' => $job->id], false) }}">
                        @csrf
                        <input type="hidden" name="preflight_id" value="{{ $preflight->id }}">
                        <button type="submit">{{ $retryScope !== null ? 'Resume migration' : 'Start migration' }}</button>
                    </form>
                @else
                    <p role="alert">This preflight is no longer current. Run preflight again before starting.</p>
                @endif
                <x-migration-panel-section title="Preflight details" class="preflight-review-details">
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
                    <p>Checked <x-display-date :value="$preflight->finished_at" /> · Valid until <x-display-date :value="$preflight->valid_until" /></p>
                    <p>New mail may change the estimate. Destination storage quota has not been checked.</p>
                    @if ($resolvedPlan)
                        <details class="preflight-folder-plan">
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
                </x-migration-panel-section>
            @endif
            @if ($enabled && in_array($job->status, ['preflight_requested', 'preflight_ready', 'preflight_failed'], true)
                && ! ($job->status === 'preflight_failed' && $retryScope !== null && $savedRetryScope !== null))
                <form class="preflight-setup-actions" method="post" action="{{ route('operator.preflight.reset', ['id' => $job->id], false) }}">
                    @csrf
                    <button class="button button-secondary" type="submit">{{ $job->status === 'preflight_requested'
                        ? 'Leave queue and edit setup' : ($job->status === 'preflight_failed' ? 'Edit migration setup' : 'Return to setup') }}</button>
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
                @if ($canReconnectSource)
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
                                            <option value="saved:{{ $account->id }}" @disabled($account->reconnect ?? false) @selected($selectedDestination === 'saved:'.$account->id)>{{ isset($account->display_name) ? $account->display_name.' · ' : '' }}{{ $account->login }} · {{ $account->host }}{{ ($account->security ?? 'tls') === 'starttls' ? ' · STARTTLS' : '' }}{{ ($account->provider ?? 'imap') !== 'imap' ? ' · '.$account->label : '' }}{{ ($account->reconnect ?? false) ? ' · Reconnect required' : '' }}</option>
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
                        <label class="migration-checkbox"><input type="checkbox" name="auto_start_after_preflight" value="1" @checked(old('auto_start_after_preflight'))> Start migration automatically after a successful preflight</label>
                    @endif
                    <div class="form-field">
                        <label for="monitoring-hours">Keep copying new mail (hours)</label>
                        <input id="monitoring-hours" name="monitoring_hours" type="number" min="1" max="{{ $followUpSettings['max_monitoring_hours'] }}" value="{{ old('monitoring_hours', $job->monitoring_hours) }}" placeholder="{{ $followUpSettings['default_monitoring_hours'] }}" aria-describedby="monitoring-hours-hint">
                        <p class="field-hint" id="monitoring-hours-hint">Leave blank to turn this off. The app keeps access to both mailboxes for this window and uses the selected folders and date filters.</p>
                        @error('monitoring_hours')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    @if ($followUpSettings['retention_hours'] > 0)
                        <p class="field-hint">Mailbox access can be retained for {{ $followUpSettings['retention_hours'] }} hours after completion for manual follow-up.</p>
                    @endif
                    <div class="form-actions"><button type="submit">{{ $preflightRequired ? 'Run preflight' : 'Start migration' }}</button></div>
                </form>
            @endunless
        @elseif ($job->status === 'test_failed' && $progress === null)
            <p>{{ (\App\Support\TestFailure::tryFrom($job->test_failure_reason ?? '') ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
        @endif
        @if ($showRecovery && $job->status !== 'preflight_failed')
            @include('operator-migration-recovery')
        @endif
        @if (! $job->archived_at && in_array($job->status, ['test_requested', 'test_running'], true))
            <form method="post" action="{{ route('operator.pause', ['id' => $job->id], false) }}">
                @csrf
                <button class="button button-secondary" type="submit">Pause migration</button>
            </form>
        @endif
        @if (! $job->archived_at && in_array($job->status, [...\App\Support\MigrationCancellation::QUEUED, ...\App\Support\MigrationCancellation::RUNNING, 'pause_requested'], true))
            <form class="danger-zone" method="post" action="{{ route('operator.cancel', ['id' => $job->id], false) }}">
                @csrf
                <p>Cancel to stop work and disconnect the source mailbox. Copied messages stay on the destination.</p>
                <button class="button-danger" type="submit">Cancel {{ str_starts_with($job->status, 'preflight_') ? 'preflight' : 'migration' }}</button>
            </form>
        @endif
        @if ($job->test_rerun_copied !== null && ($progress->kind ?? null) !== 'verify')
            <p>{{ number_format($job->test_messages_copied) }} copied · {{ number_format($job->test_messages_skipped) }} skipped · {{ number_format($job->test_rerun_copied) }} copied on rerun</p>
        @endif
        @if ($showSourceOption || $showDestinationOption || $showVerifyOption)
            <x-migration-panel-section title="More actions" class="migration-more-actions" :open="$errors->hasAny(['password', 'verification'])">
                @if ($showVerifyOption)
                    @if ($verifyNeedsDestination)
                        <p class="field-hint">Reconnect the destination to check for missing messages.</p>
                    @else
                        <form method="post" action="{{ route('operator.verify', ['id' => $job->id], false) }}">
                            @csrf
                            @if ($verifyNeedsPassword)
                                <div class="form-field">
                                    <label for="verify-password">Destination password</label>
                                    <input id="verify-password" type="password" name="password" required autocomplete="off">
                                    @error('password')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                                </div>
                            @endif
                            @error('verification')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                            <p class="field-hint">Check for missing messages without copying mail.</p>
                            <button class="button button-secondary" type="submit">Verify only</button>
                        </form>
                    @endif
                @endif
                <div class="form-actions">
                    @if ($showSourceOption)
                        <a href="{{ route('operator.mailbox.source', ['id' => $job->id], false) }}">Reconnect source mailbox</a>
                    @endif
                    @if ($showDestinationOption)
                        <a href="{{ route('operator.mailbox.destination', ['id' => $job->id, 'reconnect' => 1], false) }}">Reconnect destination mailbox</a>
                    @endif
                </div>
            </x-migration-panel-section>
        @endif
    </section>
    @unless ($showSetupPanels)
        @include('operator-migration-mailboxes')
    @endunless
    </div>
    @if ($connectionEvents->isNotEmpty())
    <x-migration-panel-section title="IMAP connection checks" class="migration-detail-history">
        <x-slot:summary>{{ $connectionEvents->count() }} recent</x-slot:summary>
        <p class="field-hint">Recent invitation connection attempts. Only the server, connection type and safe result are saved; passwords and server responses are never shown here.</p>
        @foreach ($connectionEvents as $event)
            <div class="connection-check">
                <p><strong>{{ $event->outcome === 'connected' ? 'Connected' : 'Failed' }}</strong> · <x-display-date :value="$event->created_at" /></p>
                <p>{{ $event->host }} · {{ strtoupper($event->security) }} · Port {{ $event->port }}</p>
                @if ($event->outcome === 'failed')<p>{{ \App\Support\SourceConnectionDiagnostic::guidance($event->reason) }}</p>@endif
            </div>
        @endforeach
    </x-migration-panel-section>
    @endif
    <div class="migration-detail-history" data-attempt-history>
        <x-migration-panel-section title="Attempt history">
            <x-slot:summary>{{ $attempts->count() }} recorded</x-slot:summary>
            @forelse ($attempts as $attempt)
                @php($attemptScope = \App\Support\TestJobScope::decode($attempt->scope))
                <article class="migration-history-entry">
                    <p><strong>{{ match ($attempt->kind) { 'preflight' => 'Preflight: ', 'verify' => 'Verify only: ', 'monitor' => 'Catch-up: ', 'monitor_final' => 'Final catch-up: ', 'monitor_manual' => 'Manual rerun: ', default => '' } }}{{ ucfirst($attempt->status) }}</strong> · Started <x-display-date :value="$attempt->started_at" /></p>
                    @if (in_array($attempt->status, ['running', 'pausing', 'cancelling'], true) && $attempt->phase)
                        <p>Current step: {{ ['login' => 'Checking connections', 'preview' => 'Previewing migration', 'copy' => 'Copying messages', 'rerun' => 'Verifying migration', 'verify' => 'Checking for missing messages'][$attempt->phase] ?? 'Working' }}</p>
                        <p>Last activity <x-display-date :value="$attempt->last_heartbeat_at" /> · Runtime limit <x-display-date :value="$attempt->hard_deadline_at" /></p>
                    @endif
                    @if ($attempt->finished_at)<p>Finished <x-display-date :value="$attempt->finished_at" /></p>@endif
                    @if ($attempt->kind === 'copy' && in_array($attempt->status, ['pausing', 'paused', 'cancelling', 'cancelled'], true))
                        <p>Last reported copied: {{ number_format($attempt->messages_copied_progress) }} (partial count; final total unavailable).</p>
                    @endif
                    @if ($attemptScope)
                        <p>{{ $attemptScope['destination'] }} · {{ $attemptScope['destination_host'] }}</p>
                        <p>{{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $attemptScope['folders'])) }}</p>
                    @endif
                    @if ($attempt->failure_reason)
                        <p>{{ \App\Support\TestFailure::tryFrom($attempt->failure_reason)?->guidance() ?? 'The worker could not finish this attempt.' }}</p>
                    @endif
                    @if ($attempt->kind === 'verify' && $attempt->messages_total !== null)
                        <p>{{ number_format($attempt->messages_total) }} missing</p>
                    @endif
                    @if ($attempt->copied !== null && in_array($attempt->kind, \App\Support\MigrationMonitoring::KINDS, true))
                        <p>{{ number_format($attempt->copied) }} copied</p>
                    @elseif ($attempt->copied !== null)
                        <p>{{ number_format($attempt->copied) }} copied · {{ number_format($attempt->skipped) }} skipped · {{ number_format($attempt->rerun_copied) }} copied on rerun</p>
                    @endif
                </article>
            @empty
                <p class="field-hint">Checks and transfer attempts will appear here once started.</p>
            @endforelse
        </x-migration-panel-section>
        <p class="migration-reference">Migration ID <code>{{ $job->id }}</code></p>
    </div>
</div>
@unless ($mailboxesAvailable)
    <script src="/operator-destination.js" defer></script>
@endunless
<script src="/source-folder-picker.js" defer></script>
@endsection
