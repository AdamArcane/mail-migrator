@extends('migration-layout')
@section('title', 'Mail migration')
@section('body-class', 'embedded')
@section('brand', '')
@section('content')
@php
    $freshConsent = \App\Support\GoogleCredentials::usable($job);
    $state = $job->status === 'awaiting_start' && ! $freshConsent ? 'reconnect' : $job->status;

    [$label, $detail, $tone] = match ($state) {
        'awaiting_authorization' => ['Google authorization needed', 'Authorize your Google mailbox to accept this invitation.', 'action'],
        'reconnect' => ['Reconnect Google', 'Your Google authorization needs to be renewed before the copy can start.', 'action'],
        'awaiting_start' => ['Waiting for operator approval', 'Google mailbox connected. Arcane Tech will start the migration.', 'success'],
        'test_requested' => ['Queued', 'Arcane Tech approved the request. The migration will start shortly.', 'progress'],
        'test_running' => ['Copy in progress', 'The migration is running.', 'progress'],
        'test_succeeded' => ['Migration complete', 'The verification rerun added no duplicates.', 'success'],
        'test_failed' => ['Needs review', 'Arcane Tech will review the migration result.', 'action'],
        default => ['Request received', 'Arcane Tech will review the request.', 'progress'],
    };
@endphp
<section class="migration-panel" aria-labelledby="migration-title">
    <span class="migration-icon" aria-hidden="true">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
            <rect x="3" y="5" width="18" height="14" rx="2" />
            <path d="m4 7 8 6 8-6" />
        </svg>
    </span>
    <div class="migration-summary">
        <div class="migration-heading">
            <h1 id="migration-title">Mail migration</h1>
            <span data-migration-status class="migration-status migration-status--{{ $tone }}">{{ $label }}</span>
        </div>
        <p data-migration-detail>{{ $detail }}</p>
        @include('migration-progress', ['compact' => true])
    </div>
    @if (in_array($state, ['awaiting_authorization', 'reconnect', 'awaiting_start', 'test_requested', 'test_running'], true))
        <div data-migration-actions class="migration-actions">
            @if (in_array($state, ['awaiting_authorization', 'reconnect', 'awaiting_start', 'test_requested'], true))
                <a class="button" href="{{ $invite }}" target="_blank" rel="noopener noreferrer">
                    {{ $state === 'awaiting_authorization' ? 'Connect Google' : 'Reconnect Google' }}
                    <span aria-hidden="true">↗</span><span class="visually-hidden"> (opens in a new tab)</span>
                </a>
            @endif
            <a href="{{ $refresh }}">Refresh status</a>
        </div>
    @endif
</section>
@endsection
