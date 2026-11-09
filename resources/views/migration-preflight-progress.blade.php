@php
    $ready = $job->status === 'preflight_ready';
    $failed = $job->status === 'preflight_failed';
    $queued = $job->status === 'preflight_requested';
    $previewing = ($preflight->phase ?? null) === 'preview';
    $stage = match (true) {
        $queued => 0,
        $ready => 3,
        $previewing => 2,
        default => 1,
    };
    $folders = \App\Support\TestJobScope::decode($preflight->scope ?? null)['folders'] ?? ($scope['folders'] ?? []);
    $folderIndex = $preflight->current_folder_index ?? null;
    $folder = $folders[$preflight->current_folder_slot ?? -1] ?? null;
    $headline = match (true) {
        $ready => $preflightCurrent ? 'Preflight complete. Ready for review.' : 'Preflight complete. A new check is required.',
        $failed => 'Preflight needs attention',
        $queued => 'Waiting for a worker',
        ($preflight->messages_total ?? null) !== null => 'Finalizing the preflight results',
        $previewing => 'Analyzing selected folders',
        default => 'Checking mailbox connections',
    };
@endphp
<div class="phase-tracker">
    <div class="phase-tracker-title">
        <x-tabler-icon :name="$failed ? 'alert-circle' : ($ready ? 'circle-check' : 'clock')" :size="22" />
        <div>
            <h3>{{ $headline }}</h3>
            <p class="field-hint">Preflight is a dry run. Copying requires operator approval.</p>
        </div>
    </div>
    <x-migration-phase-steps label="Preflight steps" :steps="[1 => 'Connect to mailboxes', 2 => 'Analyze folders', 3 => 'Review results']" :stage="$stage" :failed="$failed" />
    @if ($failed)
        <p class="notice notice-action" role="alert">{{ (\App\Support\TestFailure::tryFrom($job->test_failure_reason ?? '') ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
    @elseif (! $ready && ! $queued)
        @if ($previewing && $folderIndex && $folder !== null && ($preflight->messages_total ?? null) === null)
            <p class="phase-current-folder"><strong>{{ \App\Support\SourceFolders::displayName($folder) }}</strong>
                <span>Folder {{ number_format($folderIndex) }} of {{ number_format(count($folders)) }}</span></p>
            <progress max="{{ count($folders) }}" value="{{ $folderIndex - 1 }}" aria-label="Folder analysis progress"></progress>
        @else
            <progress aria-label="{{ $headline }}"></progress>
        @endif
    @endif
</div>
