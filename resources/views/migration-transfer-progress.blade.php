@php
    $queued = $job->status === 'test_requested';
    $stage = match (true) {
        $queued => 0,
        $done => 4,
        $phase === 'rerun' => 3,
        $phase === 'copy' => 2,
        default => 1,
    };
    $description = match (true) {
        $queued => 'Copying will begin when a worker is available.',
        $done => 'Copying and verification are complete.',
        $phase === 'rerun' => 'Checking whether any selected folders still have messages to copy.',
        $phase === 'copy' => 'The count includes messages copied across all selected folders in this attempt.',
        $phase === 'preview' => 'Estimating how many messages still need to be copied.',
        default => 'Preparing the source and destination mailboxes for transfer.',
    };
    $folders = \App\Support\TestJobScope::decode($progress->scope ?? null)['folders'] ?? [];
    $folderIndex = $progress->current_folder_index ?? null;
    $folder = $folders[$progress->current_folder_slot ?? -1] ?? null;
@endphp
<div class="phase-tracker">
    <div class="phase-tracker-title">
        <x-tabler-icon :name="$done ? 'circle-check' : 'clock'" :size="22" />
        <div>
            <h3>{{ $label }}</h3>
            <p class="field-hint">{{ $description }}</p>
        </div>
    </div>
    <x-migration-phase-steps label="Transfer steps" :steps="[1 => 'Prepare transfer', 2 => 'Copy messages', 3 => 'Verify results']" :stage="$stage" />

    @if (in_array($stage, [2, 3], true) && $folderIndex && $folder !== null)
        <p class="phase-current-folder">
            <strong>{{ $stage === 3 ? 'Verifying' : 'Copying' }} {{ \App\Support\SourceFolders::displayName($folder) }}</strong>
            <span>Folder {{ number_format($folderIndex) }} of {{ number_format(count($folders)) }}</span>
        </p>
    @endif

    @if (in_array($stage, [2, 3], true) || ($done && $progress?->copied !== null))
        <p class="transfer-count">
            <strong>{{ number_format($copied) }} messages copied</strong>
            @if (! $done && $total !== null)
                <span class="progress-note"> · {{ number_format($total) }} estimated to copy</span>
            @endif
        </p>
    @endif

    @if ($stage === 2 && $percent !== null)
        <progress max="100" value="{{ $percent }}" aria-label="Messages copied"></progress>
    @elseif ($stage === 3 && $folderIndex && $folder !== null)
        <progress max="{{ count($folders) }}" value="{{ $folderIndex - 1 }}" aria-label="Folder verification progress"></progress>
    @elseif ($stage > 0 && ! $done)
        <progress aria-label="{{ $label }}"></progress>
    @endif
</div>
