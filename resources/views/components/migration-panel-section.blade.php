@props(['title', 'open' => false])
<details {{ $attributes->class('migration-panel-section') }} @if ($open) open @endif>
    <summary>
        <span>{{ $title }}</span>
        @isset($summary)<span class="migration-panel-meta">{{ $summary }}</span>@endisset
    </summary>
    <div class="migration-panel-content">{{ $slot }}</div>
</details>
