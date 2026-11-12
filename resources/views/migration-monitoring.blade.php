@php
    [$monitoringLabel] = \App\Support\MigrationPresentation::followUpStatus($job, $monitoringAttemptKind) ?? ['Monitoring'];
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
