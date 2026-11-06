@extends('migration-layout')
@section('title', 'Mail migration')
@section('body-class', 'embedded')
@section('content')
<h1>Mail migration</h1>
@if (in_array($job->status, ['awaiting_authorization', 'awaiting_start'], true))
    @include('google-authorization-status')
@else
<h2>{{ match ($job->status) {
    'test_requested' => 'Test copy queued by operator',
    'test_running' => 'Test copy running',
    'test_succeeded' => 'Test copy complete',
    'test_failed' => 'Test copy could not be verified',
    default => 'Test request received',
} }}</h2>
<a class="button" href="{{ $invite }}" target="_blank" rel="noopener noreferrer">Open invitation in a new tab</a>
@endif
@endsection
