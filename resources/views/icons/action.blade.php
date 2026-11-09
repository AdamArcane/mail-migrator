<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    @switch($name)
        @case('pause')
            <rect x="5" y="4" width="4" height="16" rx="1" /><rect x="15" y="4" width="4" height="16" rx="1" />
            @break
        @case('resume')
            <path d="M7 4.5v15l12-7.5z" />
            @break
        @case('reauthorize')
            <path d="M20 7v5h-5" /><path d="M4 17v-5h5" />
            <path d="M5.5 9A7 7 0 0 1 18 7l2 5" /><path d="M18.5 15A7 7 0 0 1 6 17l-2-5" />
            @break
        @case('archive')
            <rect x="3" y="4" width="18" height="4" rx="1" /><path d="M5 8v11h14V8" /><path d="M10 12h4" />
            @break
        @case('restore')
            <path d="M4 11a8 8 0 1 1 2 7" /><path d="M4 17v-6h6" /><path d="M12 8v5l3 2" />
            @break
        @case('delete')
            <path d="M4 7h16" /><path d="M10 4h4" /><path d="M6 7l1 13h10l1-13" /><path d="M10 11v5m4-5v5" />
            @break
    @endswitch
</svg>
