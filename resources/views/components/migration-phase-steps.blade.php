@props(['label', 'steps', 'stage', 'failed' => false])

<ol class="phase-steps" aria-label="{{ $label }}">
    @foreach ($steps as $step => $name)
        <li class="{{ $step < $stage ? 'is-complete' : ($step === $stage ? ($failed ? 'needs-attention' : 'is-current') : '') }}"
            @if ($step === $stage) aria-current="step" @endif>
            <span class="phase-step-marker" aria-hidden="true">{{ $step < $stage ? '✓' : $step }}</span>
            <span>{{ $name }}</span>
        </li>
    @endforeach
</ol>
