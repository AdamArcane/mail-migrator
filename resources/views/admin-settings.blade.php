@extends('operator-layout')
@section('content')
<div class="settings-workspace">
    <div class="page-heading"><div><h1>Settings</h1><p>Manage migration follow-up, notifications, user access, and source providers.</p></div></div>
    <div class="settings-categories">
        <nav class="settings-navigation" aria-label="Settings categories">
            <a href="{{ route('admin.migration-follow-up', absolute: false) }}" @if(request()->routeIs('admin.migration-follow-up*')) aria-current="page" @endif>Migration follow-up</a>
            <a href="{{ route('admin.notifications', absolute: false) }}" @if(request()->routeIs('admin.settings', 'admin.notifications*')) aria-current="page" @endif>Notifications</a>
            <a href="{{ route('admin.users', absolute: false) }}" @if(request()->routeIs('admin.users*')) aria-current="page" @endif>Users</a>
            <a href="{{ route('admin.sources', absolute: false) }}" @if(request()->routeIs('admin.sources*', 'admin.oauth*')) aria-current="page" @endif>Source Providers</a>
        </nav>
        <div class="settings-content">@yield('settings-content')</div>
    </div>
</div>
@endsection
