@php($workspaceTheme = auth()->user()?->preferences['theme'] ?? null)
<!doctype html>
<html lang="en" data-theme="{{ $workspaceTheme ?? 'system' }}" @if($workspaceTheme === null) data-theme-fallback @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Arcane Mail Migrator</title>
    <script src="/workspace-theme.js"></script>
    <link rel="stylesheet" href="/migration.css">
    @stack('styles')
</head>
<body class="operator-ui workspace-ui">
@include('icons.tabler-sprite')
<a class="skip-link" href="#workspace-content">Skip to content</a>
<aside class="workspace-sidebar">
    <a class="product-brand" href="{{ route('operator.overview', absolute: false) }}"><span class="brand-mark" aria-hidden="true">A</span><span><strong>Arcane</strong><span>Mail Migrator</span></span></a>
    <button class="navigation-toggle" type="button" aria-expanded="false" aria-controls="workspace-navigation workspace-account" aria-label="Open navigation">
        <x-tabler-icon name="menu-2" :size="22" /><span>Menu</span>
    </button>
    <nav id="workspace-navigation" class="workspace-navigation" aria-label="Main navigation">
            @php($mailboxesSelected = request()->routeIs('operator.destinations*', 'operator.mailbox.saved') || trim($__env->yieldContent('workspace-section')) === 'destinations')
            @foreach ([['operator.overview', 'Overview', 'overview', 'dashboard'], ['operator.index', 'Migrations', 'migrations', 'arrows-exchange'], ['operator.destinations', 'Mailboxes', 'destinations', 'inbox'], ['admin.settings', 'Settings', 'settings', 'settings']] as [$route, $label, $section, $icon])
                @continue($section === 'settings' && auth()->user()?->role !== 'admin')
                @php($selected = match ($section) { 'overview' => request()->routeIs('operator.overview'), 'destinations' => $mailboxesSelected, 'settings' => request()->routeIs('admin.*') && ! request()->routeIs('admin.billing'), default => ! $mailboxesSelected && request()->routeIs('operator.*') && ! request()->routeIs('operator.overview', 'operator.preferences') })
                <a href="{{ route($route, absolute: false) }}"@if($selected) aria-current="page"@endif><x-tabler-icon :name="$icon" :size="20" />{{ $label }}</a>
            @endforeach
            @if (\App\Support\HostedWorkspace::enabled() && auth()->user()?->role === 'admin')
                <a href="{{ route('admin.billing', absolute: false) }}"@if(request()->routeIs('admin.billing')) aria-current="page"@endif>Billing</a>
            @endif
    </nav>
    <div class="workspace-footer" id="workspace-account">
        @auth
            @php($operator = auth()->user())
            <div class="account-card">
                <div class="account-identity">
                    <span class="account-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($operator->email, 0, 1)) }}</span>
                    <div class="account-details">
                        <a href="{{ route('operator.preferences', absolute: false) }}" title="Preferences for {{ $operator->email }}" @if(request()->routeIs('operator.preferences')) aria-current="page" @endif>{{ $operator->email }}</a>
                        <span>{{ ucfirst($operator->role) }}</span>
                    </div>
                    <form method="post" action="{{ route('logout', absolute: false) }}">
                        @csrf
                        <button class="account-logout" type="submit" aria-label="Sign out" title="Sign out"><x-tabler-icon name="logout" /></button>
                    </form>
                </div>
            </div>
        @endauth
        @unless(app()->environment('production'))
            <span class="environment-label">{{ ucfirst(app()->environment()) }}</span>
        @endunless
    </div>
</aside>
<div class="workspace-body">
    <div class="workspace-topbar"><nav aria-label="Breadcrumb"><a href="{{ route('operator.overview', absolute: false) }}">Workspace</a><span aria-hidden="true">/</span>@if(request()->routeIs('operator.setup', 'operator.links', 'operator.new'))<a href="{{ route('operator.index', absolute: false) }}">Migrations</a><span aria-hidden="true">/</span>@elseif(request()->routeIs('admin.*') && !request()->routeIs('admin.settings'))<a href="{{ route('admin.settings', absolute: false) }}">Settings</a><span aria-hidden="true">/</span>@endif<span aria-current="page">@yield('title')</span></nav><span class="workspace-product">Arcane Mail Migrator</span></div>
    <main id="workspace-content" tabindex="-1">@yield('content')</main>
    <footer class="page-footer">Arcane Mail Migrator · Your mail, moved with care.</footer>
</div>
@include('operator-modal')
<script src="/workspace-navigation.js" defer></script>
<script src="/operator-modals.js" defer></script>
<script src="/operator-links.js" defer></script>
@stack('scripts')
</body>
</html>
