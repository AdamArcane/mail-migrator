@extends('operator-layout')
@section('content')
<div class="settings-workspace">
    <div class="page-heading"><div><h1>Settings</h1><p>Manage notifications, user access, and OAuth connections.</p></div></div>
    <div class="settings-categories">
        <nav class="settings-navigation" aria-label="Settings categories">
            <a href="{{ route('admin.notifications', absolute: false) }}" @if(request()->routeIs('admin.settings', 'admin.notifications*')) aria-current="page" @endif>Notifications</a>
            <a href="{{ route('admin.users', absolute: false) }}" @if(request()->routeIs('admin.users*')) aria-current="page" @endif>Users</a>
            <a href="{{ route('admin.oauth', absolute: false) }}" @if(request()->routeIs('admin.oauth*')) aria-current="page" @endif>OAuth</a>
        </nav>
        <div class="settings-content">@yield('settings-content')</div>
    </div>
</div>
@endsection
