@php
    $progress = in_array($job->status, ['test_running', 'test_succeeded', 'test_failed'], true) ? $progress : null;
    $running = in_array($job->status, ['test_requested', 'test_running'], true);
    $done = $job->status === 'test_succeeded';
    $phase = $progress->phase ?? null;
    $total = $progress->messages_total ?? null;
    $copied = $progress->copied ?? $progress->messages_copied_progress ?? 0;
    $percent = $done ? 100 : ($total > 0 ? min(100, (int) floor($copied * 100 / $total)) : null);
    $compact = $compact ?? false;
    $poll = $running || ($compact && in_array($job->status, ['awaiting_authorization', 'awaiting_start'], true));
    $label = match (true) {
        $done => 'Migration complete',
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
    @if ($running || $progress)
        <p><strong>{{ $label }}</strong></p>
        @if (! $compact && $job->status === 'test_failed' && isset($progress->failure_reason))
            <p role="alert">{{ (\App\Support\TestFailure::tryFrom($progress->failure_reason) ?? \App\Support\TestFailure::Interrupted)->guidance() }}</p>
        @endif
        @if (! $compact)
        @if ($total !== null)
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
        @elseif (! $compact && ($done || $total > 0))
            <progress max="100" value="{{ $percent ?? 0 }}" aria-label="Messages copied"></progress>
        @elseif (! $compact && $running)
            <progress aria-label="{{ $label }}"></progress>
        @endif
        @if (! $compact && $phase === 'rerun' && $running)<p>Copy finished. Checking that no additional copies are needed.</p>@endif
        @if (! $compact && $progress?->progress_updated_at && $running)<p class="progress-note">Last count update {{ $progress->progress_updated_at }} UTC</p>@endif
    @endif
</section>
<script src="/migration-progress.js" defer></script>
