@if ($canRecover && $needsSource)
    @if ($canReconnectSource)
        @unless ($errors->has('retry_source') || $credentialError)
            <p>Reconnect the original source mailbox to continue.</p>
        @endunless
        <a class="button" href="{{ route('operator.mailbox.source', ['id' => $job->id], false) }}">Reconnect source mailbox</a>
    @else
        <p>Ask the recipient to reopen their invitation and reconnect the source mailbox.</p>
        @if ($job->status === 'cancelled' || (! $job->has_operator_links && in_array($job->status, ['test_failed', 'preflight_failed'], true)))
            <form method="post" action="{{ route('operator.reauthorize', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit">Request fresh authorization</button>
            </form>
        @elseif ($job->has_operator_links)
            <a class="button" href="{{ route('operator.links', ['id' => $job->id], false) }}" data-modal-open data-modal-title="Source invitation links">Open invitation links</a>
        @endif
    @endif
@elseif ($canRecover && $savedRetryScope !== null)
    @if ($retryNeedsDestination || $errors->has('retry_destination'))
        <p>Reconnect the original destination to continue with the saved folders.</p>
        <a class="button" href="{{ route('operator.mailbox.destination', ['id' => $job->id, 'reconnect' => 1], false) }}">Reconnect destination mailbox</a>
    @else
        @if ($recoveringFollowUp && ($canReconnectSource || $mailboxesAvailable))
            <div class="form-actions">
                @if ($canReconnectSource)
                    <a href="{{ route('operator.mailbox.source', ['id' => $job->id], false) }}">Reconnect source mailbox</a>
                @endif
                @if ($mailboxesAvailable)
                    <a href="{{ route('operator.mailbox.destination', ['id' => $job->id, 'reconnect' => 1], false) }}">Reconnect destination mailbox</a>
                @endif
            </div>
        @endif
        <form class="migration-retry-form" method="post" action="{{ route('operator.retry', ['id' => $job->id], false) }}">
            @csrf
            <p>{{ $retryScope === null
                ? 'Run the connection and folder checks again. You can review the results before starting the copy.'
                : 'Preflight checks the saved mailboxes and folders. If it passes, copying resumes and skips messages already on the destination.' }}</p>
            @if ($retryNeedsPassword)
                <div class="form-field">
                    <label for="retry-password">Destination password</label>
                    <input id="retry-password" type="password" name="password" required autocomplete="off">
                    @error('password', 'retry')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </div>
            @endif
            <div class="form-actions">
                @if ($retryScope !== null)
                    <button type="submit" name="auto_start_after_preflight" value="1">{{ $job->status === 'awaiting_start' ? 'Resume migration' : 'Retry migration' }}</button>
                    <button class="button button-secondary" type="submit">Run preflight only</button>
                @else
                    <button type="submit">Run preflight again</button>
                @endif
            </div>
        </form>
    @endif
@elseif ($canRecover && $job->status === 'test_failed')
    @if ($scope === null)
        <form method="post" action="{{ route('operator.retry', ['id' => $job->id], false) }}">
            @csrf
            <p>Choose the destination and folders before running this migration again.</p>
            <button type="submit">Open migration setup</button>
        </form>
    @else
        <p>The saved scope is unavailable. Check the mailbox configuration before retrying.</p>
    @endif
@endif
