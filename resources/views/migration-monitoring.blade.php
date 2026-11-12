@php
    $monitoringEnded = $job->monitoring_ends_at !== null
        && \Illuminate\Support\Carbon::parse($job->monitoring_ends_at)->lte(now());
    $monitoringLabel = match (true) {
        $job->monitoring_status === 'stopping' => 'Stopping · finishing current pass',
        $job->monitoring_status === 'stopped' => $job->monitoring_ends_at === null ? 'Rerun stopped' : 'Monitoring stopped',
        $job->monitoring_status === 'rerun' => $job->monitoring_attempt_id === null ? 'Manual rerun queued' : 'Manual rerun running',
        $job->monitoring_status === 'rerun_complete' => 'Manual rerun complete',
        $job->monitoring_status === 'rerun_failed' => 'Manual rerun incomplete',
        $job->monitoring_status === 'expired' => 'Monitoring expired · final check complete',
        $job->monitoring_status === 'expired_incomplete' => 'Monitoring expired · final check incomplete',
        $job->monitoring_status === 'failed' => 'Monitoring needs attention',
        $monitoringAttemptKind === 'monitor_final' => 'Final check running',
        $monitoringEnded && $job->monitoring_attempt_id !== null => 'Finishing current pass · final check pending',
        $monitoringEnded => 'Final check pending',
        $job->monitoring_attempt_id !== null => 'Copying new mail',
        $job->monitoring_checked_at === null => 'Initial catch-up pending',
        default => 'Monitoring for new mail',
    };
    $monitoringError = match ($job->monitoring_failure) {
        'connection' => 'A mailbox connection or the approved scope is no longer available.',
        'connection_temporary' => 'A mailbox could not be reached. The app will try to connect again.',
        'retention_expired' => 'Retained mailbox access expired before the rerun started.',
        'deadline' => 'The worker did not start the final check within the allowed time.',
        null => null,
        default => \App\Support\TestFailure::tryFrom($job->monitoring_failure)?->guidance(),
    };
@endphp
<div class="preflight-ready">
    <p><strong>{{ $monitoringLabel }}</strong></p>
    @if ($monitoringOpen && $job->monitoring_ends_at !== null)
        <p>Monitoring window ends <x-display-date :value="$job->monitoring_ends_at" />.</p>
    @endif
    <p>{{ number_format($job->monitoring_copied) }} {{ $job->monitoring_ends_at === null ? 'copied on rerun' : 'copied during monitoring' }}
        @if ($job->monitoring_checked_at) · Last successful check <x-display-date :value="$job->monitoring_checked_at" /> @endif
    </p>
    @if ($monitoringError)<p role="status">{{ $monitoringError }}</p>@endif
    @if (! $job->archived_at && in_array($job->monitoring_status, ['active', 'rerun'], true))
        <form method="post" action="{{ route('operator.monitoring.stop', ['id' => $job->id], false) }}">
            @csrf
            <button type="submit" class="button button-secondary">{{ $job->monitoring_status === 'rerun' ? 'Stop rerun' : 'Stop monitoring' }}</button>
        </form>
    @endif
</div>
