@extends('migration-layout')
@section('title', 'Migration details')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <a class="back-link" href="{{ route('operator.index', absolute: false) }}">← Migrations</a>
    <div class="page-heading">
        <div>
            <h1>{{ $job->name ?: 'Unnamed migration' }}</h1>
            <p>Review the connected mailbox and choose what to copy.</p>
        </div>
    </div>
    @if (session('operator_notice'))
        <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
    @endif
    <section class="operator-card form-card" aria-labelledby="setup-heading">
        <h2 id="setup-heading">Migration setup</h2>
        @include('migration-progress')
        @if ($credentialError)<p class="notice notice-action" role="alert">{{ $credentialError }}</p>@endif
        <p><strong>Connected source mailbox:</strong> {{ $job->google_authorized_email ?? 'Waiting for the recipient to choose and authorize a mailbox' }}</p>
        @if (! $active)
            <p>This invitation has expired or been revoked.</p>
        @elseif ($job->status === 'awaiting_authorization')
            <p>Waiting for the recipient to authorize Google.</p>
        @elseif ($job->status === 'awaiting_start' && ! $fresh)
            <p>Ask the recipient to reopen their invitation and reconnect Google before starting.</p>
        @elseif ($job->status === 'awaiting_start' && ! $sourceApproved)
            <p>Reconnect the source mailbox before continuing.</p>
        @elseif ($job->status === 'awaiting_start' && ! $enabled)
            <p>Manual start is unavailable.</p>
        @elseif ($job->status === 'awaiting_start' && $retryScope !== null)
            @php
                $resumeAccount = ($retryScope['managed_destination'] ?? false) ? $savedDestinations->first(
                    fn ($account) => $account->host === $retryScope['destination_host'] && $account->login === $retryScope['destination']
                ) : null;
            @endphp
            <h3>Resume migration</h3>
            <p>The original destination and folders are saved. Already-copied messages will be checked and skipped.</p>
            <p><strong>Destination:</strong> {{ $retryScope['destination'] }} · {{ $retryScope['destination_host'] }}</p>
            <p><strong>Folders:</strong> {{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $retryScope['folders'])) }}</p>
            <form method="post" action="{{ route('operator.start', ['id' => $job->id], false) }}">
                @csrf
                <input type="hidden" name="source_review_token" value="{{ $sourceReviewToken }}">
                @if (($retryScope['managed_destination'] ?? false) && ! $resumeAccount)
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
                    <button type="submit">Resume migration</button>
                @endif
            </form>
        @elseif ($job->status === 'awaiting_start')
            <p><a href="{{ route('operator.setup', ['id' => $job->id, 'refresh_folders' => 1], false) }}">Refresh source folders</a></p>
            @if ($folders === null)
                <p role="alert">Could not list folders from the connected Google mailbox. Refresh the list to try again.</p>
            @elseif ($folders === [])
                <p>No folders are visible over IMAP. Check the Gmail account’s IMAP settings, then refresh the list.</p>
            @else
                @php
                    $selectedFolders = old('folders', $scope['folders'] ?? []);
                    $managedScope = ($scope['managed_destination'] ?? false) === true;
                    $previousAccount = $managedScope ? $savedDestinations->first(
                        fn ($account) => $account->host === $scope['destination_host'] && $account->login === $scope['destination']
                    ) : null;
                    $selectedDestination = old('destination', $managedScope
                        ? ($previousAccount ? 'saved:'.$previousAccount->id : 'new')
                        : ($scope['destination'] ?? ''));
                @endphp
                <form method="post" action="{{ route('operator.start', ['id' => $job->id], false) }}">
                    @csrf
                    <input type="hidden" name="source_review_token" value="{{ $sourceReviewToken }}">
                    <div class="form-field">
                        <label for="destination">Destination mailbox</label>
                        <select id="destination" name="destination" required>
                            <option value="">Choose a destination</option>
                            @if ($savedDestinations->isNotEmpty())
                                <optgroup label="Saved destinations">
                                    @foreach ($savedDestinations as $account)
                                        <option value="saved:{{ $account->id }}" @selected($selectedDestination === 'saved:'.$account->id)>{{ $account->login }} · {{ $account->host }}</option>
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
                            <option value="new" @selected($selectedDestination === 'new')>Add a new destination</option>
                        </select>
                        @error('destination')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <fieldset id="new-destination" class="form-field folder-options">
                        <legend>New destination details</legend>
                        @include('destination-fields', [
                            'defaultHost' => $managedScope ? $scope['destination_host'] : '',
                            'defaultLogin' => $managedScope ? $scope['destination'] : '',
                        ])
                        <label>
                            <input type="checkbox" name="save_destination" value="1" @checked(old('save_destination') === '1')>
                            Save to Destinations for future migrations
                        </label>
                        <p class="field-hint">Leave this unchecked to use the new account only for this migration.</p>
                        @error('save_destination')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </fieldset>
                    <fieldset class="form-field folder-options">
                        <legend>Source folders</legend>
                        <p class="field-hint">Choose the folders to copy. Select each subfolder you want to include.</p>
                        @include('source-folder-tree', ['nodes' => $folders])
                        @foreach (array_unique(array_merge($errors->get('folders'), ...array_values($errors->get('folders.*')))) as $message)
                            <p class="field-error" role="alert">{{ $message }}</p>
                        @endforeach
                    </fieldset>
                    <p>Review the connected source mailbox, destination, and selected folders before starting. Your approval applies to this connection; reconnecting requires a new review.</p>
                    <div class="form-actions"><button type="submit">Start migration</button></div>
                </form>
            @endif
        @else
            <p>{{ match ($job->status) {
                'test_requested' => 'Queued',
                'test_running' => 'Copy in progress',
                'test_succeeded' => 'Migration complete',
                'test_failed' => 'Migration needs review',
                default => 'Pending',
            } }}</p>
        @endif
        @if ($scope !== null && $job->status !== 'awaiting_start')
            <p><strong>Migration destination:</strong> {{ $scope['destination'] }} · {{ $scope['destination_host'] }}</p>
            <p><strong>Saved folders:</strong> {{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $scope['folders'])) }}</p>
        @endif
        @if ($job->test_rerun_copied !== null)
            <p>{{ number_format($job->test_messages_copied) }} copied · {{ number_format($job->test_messages_skipped) }} skipped · {{ number_format($job->test_rerun_copied) }} copied on rerun</p>
        @endif
        @if ($job->status === 'test_failed')
            <p>{{ (\App\Support\TestFailure::tryFrom($job->test_failure_reason ?? '') ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
            @if ($active && $enabled)
                <form method="post" action="{{ route('operator.reauthorize', ['id' => $job->id], false) }}">
                    @csrf
                    <button type="submit">Request fresh authorization</button>
                </form>
            @endif
        @endif
    </section>
    @if ($attempts->isNotEmpty())
        <section class="operator-card form-card" aria-labelledby="attempt-heading">
            <h2 id="attempt-heading">Attempt history</h2>
            @foreach ($attempts as $attempt)
                @php($attemptScope = \App\Support\TestJobScope::decode($attempt->scope))
                <article>
                    <p><strong>{{ ucfirst($attempt->status) }}</strong> · Started {{ $attempt->started_at }} UTC</p>
                    @if ($attempt->status === 'running' && $attempt->phase)
                        <p>Current step: {{ ['login' => 'Checking connections', 'preview' => 'Previewing migration', 'copy' => 'Copying messages', 'rerun' => 'Verifying migration'][$attempt->phase] ?? 'Working' }}</p>
                        <p>Last activity {{ $attempt->last_heartbeat_at }} UTC · Runtime limit {{ $attempt->hard_deadline_at }} UTC</p>
                    @endif
                    @if ($attempt->finished_at)<p>Finished {{ $attempt->finished_at }} UTC</p>@endif
                    @if ($attemptScope)
                        <p>{{ $attemptScope['destination'] }} · {{ $attemptScope['destination_host'] }}</p>
                        <p>{{ implode(', ', array_map(\App\Support\SourceFolders::displayName(...), $attemptScope['folders'])) }}</p>
                    @endif
                    @if ($attempt->failure_reason)
                        <p>{{ \App\Support\TestFailure::from($attempt->failure_reason)->guidance() }}</p>
                    @endif
                    @if ($attempt->copied !== null)
                        <p>{{ number_format($attempt->copied) }} copied · {{ number_format($attempt->skipped) }} skipped · {{ number_format($attempt->rerun_copied) }} copied on rerun</p>
                    @endif
                </article>
            @endforeach
        </section>
    @endif
</div>
<script src="/operator-destination.js" defer></script>
@endsection
