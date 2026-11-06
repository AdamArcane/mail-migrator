@extends('migration-layout')
@section('title', 'Mail migration')
@section('content')
<h1>Mail migration</h1>
<p>{{ match ($status) {
    'awaiting_authorization' => 'Waiting for Google authorization',
    'awaiting_start' => 'Waiting for operator approval',
    'test_requested' => 'Test copy queued by operator',
    'test_running' => 'Test copy running',
    'test_succeeded' => 'Test copy complete',
    'test_failed' => 'Test copy could not be verified',
    default => 'Test request received',
} }}</p>
<a class="button" href="{{ $invite }}" target="_blank" rel="noopener noreferrer">Open invitation in a new tab</a>
<p>Use the new tab to authorize Google or check the latest status. Test copies start only after operator approval.</p>
@endsection
