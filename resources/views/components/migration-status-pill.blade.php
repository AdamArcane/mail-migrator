@props(['tone', 'label'])
@php
    $icon = match ($tone) {
        'ready' => 'circle-check',
        'progress' => 'clock',
        'attention' => 'alert-circle',
        default => 'circle-dashed',
    };
@endphp
<span class="status-pill status-pill--{{ $tone }} icon-label"><x-tabler-icon :name="$icon" :size="14" />{{ $label }}</span>
