@extends('migration-layout')
@section('title', 'Connect mailbox')
@section('content')
    <h1>Connect your {{ $label }} mailbox</h1>
    <p>Sign in with your provider to allow mailbox access. Your operator will review the connection before copying mail.</p>
    <p><a class="button" href="{{ $url }}" rel="noreferrer">Sign in with {{ $label }}</a></p>
    <p><a href="{{ route('migration.status', ['id' => $id], false) }}">Back to invitation</a></p>
@endsection
