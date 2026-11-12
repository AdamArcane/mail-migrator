@php
    $canViewLinks = ! $job->archived_at && $active && $job->has_operator_links;
    $canStopFollowUp = ! $job->archived_at && $job->status === 'test_succeeded'
        && in_array($job->monitoring_status ?? null, ['active', 'rerun'], true);
    $canArchiveOrDelete = \App\Support\MigrationRecord::canArchiveOrDelete($job);
    $showWorkflowActions = ($includeWorkflowActions ?? false) && ! $job->archived_at && $active;
    $manual = $job->start_policy === 'manual';
    $canPause = $showWorkflowActions && $manual && in_array($job->status, ['test_requested', 'test_running'], true);
    $canResume = $showWorkflowActions && $enabled && $manual && $job->status === 'paused';
    $canReauthorize = ! ($job->operator_source ?? false) && $showWorkflowActions && $enabled && ! $fresh && in_array($job->status, ['test_failed', 'cancelled'], true);
@endphp
<details class="migration-actions-menu" name="migration-actions">
    <summary aria-label="Migration actions for {{ $job->name ?: 'Unnamed migration' }}" title="Migration actions">
        <x-tabler-icon name="dots-vertical" :size="20" />
    </summary>
    <div class="migration-actions-popover">
        @if ($canViewLinks)
            <a href="{{ route('operator.links', ['id' => $job->id], false) }}" data-modal-open data-modal-title="Invitation links"><x-tabler-icon name="link" />View links</a>
        @endif
        @if ($canPause)
            <form method="post" action="{{ route('operator.pause', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit"><x-tabler-icon name="player-pause" />Pause migration</button>
            </form>
        @elseif ($canResume)
            <form method="post" action="{{ route('operator.resume', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit"><x-tabler-icon name="player-play" />Resume migration</button>
            </form>
        @endif
        @if ($canStartFollowUp ?? false)
            <a href="{{ route('operator.monitoring.form', ['id' => $job->id], false) }}" data-modal-open data-modal-title="Start monitoring"><x-tabler-icon name="clock" />Start monitoring</a>
            <form method="post" action="{{ route('operator.follow-up.start', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit" name="follow_up" value="rerun"><x-tabler-icon name="player-play" />Rerun migration</button>
            </form>
        @endif
        @if ($canStopFollowUp)
            <form method="post" action="{{ route('operator.monitoring.stop', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit"><x-tabler-icon name="x" />{{ $job->monitoring_status === 'rerun' ? 'Stop rerun' : 'Stop monitoring' }}</button>
            </form>
        @endif
        @if ($canReauthorize)
            <form method="post" action="{{ route('operator.reauthorize', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit"><x-tabler-icon name="key" />Request fresh authorization</button>
            </form>
        @endif
        @if ($job->archived_at)
            <form method="post" action="{{ route('operator.restore', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit"><x-tabler-icon name="restore" />Restore migration</button>
            </form>
        @elseif ($canArchiveOrDelete)
            <form method="post" action="{{ route('operator.archive', ['id' => $job->id], false) }}">
                @csrf
                <button type="submit"><x-tabler-icon name="archive" />Archive migration</button>
            </form>
        @endif
        @if ($canArchiveOrDelete)
            <a href="{{ route('operator.delete.confirm', ['id' => $job->id], false) }}" data-modal-open data-modal-title="Delete migration"><x-tabler-icon name="trash" />Delete migration</a>
        @endif
        @if (! ($canViewLinks || $canPause || $canResume || ($canStartFollowUp ?? false) || $canStopFollowUp || $canReauthorize || $job->archived_at || $canArchiveOrDelete))
            <p>No actions available while this migration is running or stopping.</p>
        @endif
    </div>
</details>
