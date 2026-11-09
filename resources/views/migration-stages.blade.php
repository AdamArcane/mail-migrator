@php
    $stage = match (true) {
        $job->status === 'awaiting_authorization' => 0,
        $job->status === 'awaiting_start' => 1,
        str_starts_with($job->status, 'preflight_') => 2,
        in_array($job->status, ['pause_requested', 'paused'], true) => 3,
        in_array($job->status, ['cancel_requested', 'cancelled'], true) => (($progress->kind ?? $attempts->first()?->kind ?? null) === 'copy' ? 3 : 2),
        default => 3,
    };
    $finished = $job->status === 'test_succeeded';
@endphp
<ol class="migration-stages" data-migration-stages aria-label="Migration stages">
    @foreach (['Connection', 'Setup', 'Preflight', 'Transfer & Results'] as $index => $stageLabel)
        <li class="{{ $finished || $index < $stage ? 'stage-complete' : ($index === $stage ? 'stage-current' : '') }}" @if(!$finished && $index === $stage) aria-current="step" @endif><span class="stage-number" aria-hidden="true">{{ $finished || $index < $stage ? '✓' : $index + 1 }}</span><span>{{ $stageLabel }}<span class="visually-hidden">{{ $finished || $index < $stage ? ': completed' : ($index === $stage ? ': current stage' : ': upcoming') }}</span></span></li>
    @endforeach
</ol>
