@extends('migration-layout')
@section('title', 'Admin settings')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <a class="back-link" href="{{ route('operator.index', absolute: false) }}">← Migrations</a>
    <div class="page-heading"><div><h1>Admin settings</h1><p>Manage notifications for the migration service.</p></div></div>
    <section class="operator-card form-card">
        <h2>Notifications</h2>
        <p>Receive email when a migration needs review or the service needs attention.</p>
        <p><span class="status-pill status-pill--{{ $enabled ? 'ready' : 'neutral' }}">{{ $enabled ? 'Email enabled' : 'Email disabled' }}</span></p>
        <a class="button" href="{{ route('admin.notifications', absolute: false) }}">Set up notifications</a>
    </section>
</div>
@endsection
