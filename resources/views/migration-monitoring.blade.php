@php
    [$monitoringLabel] = \App\Support\MigrationPresentation::followUpStatus($job, $monitoringAttemptKind) ?? ['Monitoring'];
    $failure = \App\Support\TestFailure::tryFrom($job->monitoring_failure ?? '');
    $side = $failure?->authenticationSide();
    $sourceHost = $scope['source_host'] ?? $job->imap_host ?? \App\Support\MailboxConnection::oauthHost($job->source_provider);
    $destinationHost = $scope['destination_host'] ?? null;
    $isLoginFailure = $side !== null || $failure === \App\Support\TestFailure::ImapAuthenticationFailed;
    $failedAttempt = $isLoginFailure ? $attempts->first(fn ($attempt) =>
        in_array($attempt->kind, \App\Support\MigrationMonitoring::KINDS, true)
        && $attempt->status === 'failed' && $attempt->failure_reason === $job->monitoring_failure) : null;
    $monitoringError = match ($job->monitoring_failure) {
        'connection' => 'A mailbox connection or the approved scope is no longer available.',
        'connection_temporary' => 'A mailbox could not be reached. The app will try to connect again.',
        'retention_expired' => 'Retained mailbox access expired before the rerun started.',
        'deadline' => 'The worker did not start the final check within the allowed time.',
        null => null,
        default => $failure?->guidance() ?? 'The worker could not finish this check.',
    };
@endphp
<div class="{{ $followUpNeedsAttention ? 'notice notice-action monitoring-warning' : 'preflight-ready' }}">
    <p class="notice-label">{{ $followUpNeedsAttention ? 'The follow-up stopped before it finished.' : $monitoringLabel }}</p>
    @if ($monitoringError)<p>{{ $monitoringError }}</p>@endif
    @if ($isLoginFailure)
        @if ($side === 'source' && $sourceHost)
            <p><strong>Source</strong> {{ $sourceHost }}</p>
        @elseif ($side === 'destination' && $destinationHost)
            <p><strong>Destination</strong> {{ $destinationHost }}</p>
        @else
            <p><strong>Source</strong> {{ $sourceHost }} · <strong>Destination</strong> {{ $destinationHost }}</p>
        @endif
        <p>Later checks sign in again. A changed password, expired or revoked authorization, or an account access restriction can cause a previously working login to fail.</p>
    @endif
    @if ($monitoringOpen && $job->monitoring_ends_at !== null)
        <p>Monitoring window ends <x-display-date :value="$job->monitoring_ends_at" />.</p>
    @endif
    <p>{{ number_format($job->monitoring_copied) }} {{ $job->monitoring_ends_at === null ? 'copied on rerun' : 'copied during monitoring' }}
        @if ($job->monitoring_checked_at) · Last successful check <x-display-date :value="$job->monitoring_checked_at" /> @endif
        @if ($failedAttempt) · Failed check <x-display-date :value="$failedAttempt->finished_at" /> @endif
    </p>
    @if ($canRecoverFollowUp)
        <p>{{ match ($side) {
            'source' => 'Reconnect the original source, then run preflight.',
            'destination' => 'Reconnect the original destination, then run preflight.',
            default => 'Check the original mailbox connections, then run preflight.',
        } }} Messages already copied stay on the destination.</p>
        <form method="post" action="{{ route('operator.follow-up.recover', ['id' => $job->id], false) }}">
            @csrf
            <button type="submit">Recover follow-up</button>
        </form>
    @elseif ($followUpNeedsAttention && ! $job->archived_at && ! $active)
        <p>The original invitation has expired. Start a new migration with the same mailboxes and folders to catch up.</p>
        <p><a href="{{ route('operator.new', absolute: false) }}">New migration</a></p>
    @endif
    @if (! $job->archived_at && in_array($job->monitoring_status, ['active', 'rerun'], true))
        <form method="post" action="{{ route('operator.monitoring.stop', ['id' => $job->id], false) }}">
            @csrf
            <button type="submit" class="button button-secondary">{{ $job->monitoring_status === 'rerun' ? 'Stop rerun' : 'Stop monitoring' }}</button>
        </form>
    @endif
</div>
