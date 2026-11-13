@php
    $progress = in_array($job->status, ['test_running', 'verify_running', 'test_succeeded', 'test_failed', 'pause_requested', 'paused', 'cancel_requested', 'cancelled'], true) ? $progress : null;
    $running = in_array($job->status, ['test_requested', 'test_running', 'verify_requested', 'verify_running', 'pause_requested', 'cancel_requested'], true);
    $done = $job->status === 'test_succeeded';
    $verifying = in_array($job->status, ['verify_requested', 'verify_running'], true);
    $verification = $verifying || ($progress->kind ?? null) === 'verify';
    $phase = $progress->phase ?? null;
    $total = $progress->messages_total ?? null;
    $copied = $progress->copied ?? $progress->messages_copied_progress ?? 0;
    $percent = $done ? 100 : ($total > 0 ? min(100, (int) floor($copied * 100 / $total)) : null);
    $compact = $compact ?? false;
    $showMonitoring = ($showOperatorStatus ?? false) && $done && isset($job->monitoring_status);
    $monitoringOpen = $showMonitoring && in_array($job->monitoring_status, \App\Support\MigrationMonitoring::OPEN, true);
    $poll = empty($job->archived_at) && (in_array($job->status, ['preflight_requested', 'preflight_running'], true) || $running || $monitoringOpen || ($compact && in_array($job->status, ['awaiting_authorization', 'awaiting_start', 'preflight_ready', 'preflight_failed', 'test_failed', 'paused', 'cancelled'], true)));
    $label = match (true) {
        $job->status === 'cancel_requested' => 'Stopping migration',
        $job->status === 'cancelled' => 'Migration cancelled',
        $job->status === 'pause_requested' => 'Pausing migration',
        $job->status === 'paused' => 'Migration paused',
        $done => $showMonitoring ? 'Initial transfer complete' : 'Migration complete',
        $job->status === 'test_failed' => 'Migration needs review',
        $job->status === 'test_requested' => 'Waiting to start',
        $phase === 'copy' => 'Copying messages',
        $phase === 'rerun' => 'Verifying copied messages',
        $phase === 'preview' => 'Counting messages to transfer',
        default => 'Checking connections',
    };
    if ($compact && $job->status === 'test_running') $label = 'Migration in progress';
@endphp
<section id="migration-progress" class="migration-progress" data-poll="{{ $poll ? 'true' : 'false' }}" aria-label="Migration progress" aria-live="polite">
    @if ($showMonitoring && ($followUpNeedsAttention ?? false))
        @include('migration-monitoring')
    @endif
    @if (! $compact && empty($job->archived_at) && in_array($job->status, ['preflight_requested', 'preflight_running', 'preflight_ready', 'preflight_failed'], true))
        @include('migration-preflight-progress')
    @elseif ($verification)
        @if ($verifying)
            <p><strong>{{ $job->status === 'verify_requested' ? 'Verification queued' : 'Checking for missing messages' }}</strong></p>
            @unless ($compact)
                <p>This check uses the original scope and makes no changes to either mailbox.</p>
                @php
                    $verifyFolders = \App\Support\TestJobScope::decode($progress->scope ?? null)['folders'] ?? [];
                    $verifyFolder = $verifyFolders[$progress->current_folder_slot ?? -1] ?? null;
                @endphp
                @if ($verifyFolder !== null)
                    <p>Checking {{ \App\Support\SourceFolders::displayName($verifyFolder) }} · Folder {{ $progress->current_folder_index }} of {{ count($verifyFolders) }}</p>
                @endif
            @endunless
            <progress aria-label="Verification progress"></progress>
        @elseif (! $compact && $total !== null)
            @if ($total === 0)
                <p><strong>Verification complete.</strong> No messages remain to copy in the original scope.</p>
            @else
                <p class="verification-result"><strong>{{ number_format($total) }} {{ $total === 1 ? 'message is' : 'messages are' }} still missing from the destination.</strong></p>
            @endif
        @elseif (! $compact && isset($progress->failure_reason))
            <p role="alert">{{ (\App\Support\TestFailure::tryFrom($progress->failure_reason) ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
        @endif
    @elseif ($showTransferTracker ?? false)
        @include('migration-transfer-progress')
    @elseif ($running || $progress)
        @if ((! $compact && ! ($showOperatorStatus ?? false)) || ($compact && ! ($job->google_oauth ?? true)))<p><strong>{{ $label }}</strong></p>@endif
        @if (! $compact && $job->status === 'test_failed' && isset($progress->failure_reason))
            <p role="alert">{{ (\App\Support\TestFailure::tryFrom($progress->failure_reason) ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
        @endif
        @if (! $compact)
        @if (in_array($job->status, ['cancel_requested', 'cancelled', 'pause_requested', 'paused'], true))
            @if ($progress?->kind === 'copy')
            <p>Last reported copied count: <strong>{{ number_format($copied) }}</strong>. Additional messages may have reached the destination before the worker stopped.</p>
            @else
                <p>No copy was started by this check.</p>
            @endif
        @elseif ($total !== null && ! (($showOperatorStatus ?? false) && $job->status === 'test_failed'))
            <p>Messages to transfer: <strong>{{ number_format($total) }}</strong> <span class="progress-note">(preview estimate)</span></p>
            <p>
                {{ number_format($copied) }} messages copied
                @if ($percent !== null)
                    · {{ $percent }}% of planned copy
                @endif
            </p>
        @elseif ($done && $progress?->copied !== null)
            <p>{{ number_format($copied) }} messages copied</p>
        @elseif ($job->status === 'test_running')
            <p>Calculating the message total…</p>
        @endif
        @endif
        @if ($compact && $running)
            <progress aria-label="Migration in progress"></progress>
        @elseif (! $compact && ! in_array($job->status, ['cancel_requested', 'cancelled', 'pause_requested', 'paused'], true) && ($done || ($total > 0 && ($running || ! ($showOperatorStatus ?? false)))))
            <progress max="100" value="{{ $percent ?? 0 }}" aria-label="Messages copied"></progress>
        @elseif (! $compact && $running)
            <progress aria-label="{{ $label }}"></progress>
        @endif
        @if (! $compact && $phase === 'rerun' && $running)<p>Copy finished. Checking that no additional copies are needed.</p>@endif
        @if (! $compact && $progress?->progress_updated_at && $running)<p class="progress-note">Last progress update <x-display-date :value="$progress->progress_updated_at" /></p>@endif
    @endif
    @if ($showMonitoring && ! ($followUpNeedsAttention ?? false))
        @include('migration-monitoring')
    @endif
    @if ($canStartFollowUp ?? false)
        @include('migration-follow-up-actions')
    @endif
</section>
<script src="/migration-progress.js" defer></script>
