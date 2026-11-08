@extends('migration-layout')
@section('title', 'Mail migration')
@section('body-class', 'embedded')
@section('brand', '')
@section('content')
@php
    $recipientStatus = \App\Support\RecipientStatus::for($job);
    $label = $recipientStatus['label'];
    $detail = $recipientStatus['detail'];
    $tone = $recipientStatus['tone'];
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
            <span data-migration-status data-state="{{ $job->status }}" class="migration-status migration-status--{{ $tone }}">{{ $label }}</span>
        </div>
        <p data-migration-detail>{{ $detail }}</p>
        @include('migration-progress', ['compact' => true])
    </div>
    <div data-migration-actions class="migration-actions">
        <a class="button" href="{{ $invite }}" target="_top">
            {{ $recipientStatus['needs_connection'] ? 'Connect mailbox' : 'View migration status' }}
        </a>
    </div>
</section>
@endsection
