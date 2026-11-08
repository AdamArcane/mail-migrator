@extends('migration-layout')
@section('title', 'Mail migration invitation')
@section('content')
    <p class="eyebrow">YOUR MAILBOX MIGRATION</p>
    <h1>{{ in_array($job->status, ['awaiting_authorization', 'awaiting_start'], true) ? 'Mail migration invitation' : 'Mail migration' }}</h1>
    @if (! $job->google_oauth && in_array($job->status, ['awaiting_authorization', 'awaiting_start'], true))
        <p>Connect your mailbox to get started. We’ll handle the migration after you connect.</p>
    @endif
    @include('migration-progress', ['progress' => $progress ?? null, 'compact' => true])
    @if ($job->google_oauth && $job->google_authorized_email)
        <p><strong>Connected mailbox:</strong> {{ $job->google_authorized_email }}</p>
    @endif

    @if (($job->source_provider ?? 'google') === 'imap' && $job->imap_host)
        <p><strong>Source server:</strong> {{ $job->imap_host }} · {{ strtoupper($job->imap_security) }} · Port {{ $job->imap_port }}</p>
    @endif
    <div data-migration-feedback aria-live="assertive">
        @if (session('google_errors.'.$job->id))
            <p class="notice notice-action" role="alert">{{ session('google_errors.'.$job->id) }}</p>
        @endif
    </div>

    <div class="recipient-status-card" data-migration-status data-state="{{ $job->status }}">
    @if ($job->google_oauth)
        @php
            $recipientStatus = \App\Support\RecipientStatus::for($job);
        @endphp
        <h2>{{ $recipientStatus['label'] }}</h2>
        <p>{{ $recipientStatus['detail'] }}</p>
        @include('google-authorization-status')
    @elseif ($provider !== null)
        <h2>Simulate {{ $providers[$provider] }} authorization</h2>
        <form method="post" action="{{ route('migration.authorize', ['id' => $job->id, 'provider' => $provider], false) }}">
            @csrf
            <button type="submit">Confirm test authorization</button>
        </form>
        <p><a href="{{ route('migration.status', ['id' => $job->id], false) }}">Back to status</a></p>
    @elseif ($job->status === 'awaiting_authorization')
        <h2>Waiting for test authorization</h2>
        <ul>
            @foreach ($providers as $key => $name)
                <li><a href="{{ route('migration.consent', ['id' => $job->id, 'provider' => $key], false) }}">Simulate {{ $name }} authorization</a></li>
            @endforeach
        </ul>
    @elseif ($job->status === 'awaiting_start')
        <h2>Waiting for operator approval</h2>
        <p>{{ $providers[$job->mock_provider] }} test authorization recorded.</p>
    @elseif ($job->status === 'test_requested')
        <p>Your migration will start shortly.</p>
    @elseif ($job->status === 'test_running')
        <p>Your messages are being migrated. This page updates automatically.</p>
    @elseif ($job->status === 'cancel_requested')
        <p>The operator is stopping this migration. This page updates automatically.</p>
    @elseif ($job->status === 'cancelled')
        <p>This migration was cancelled. Messages already copied remain on the destination. The operator can arrange a retry.</p>
    @elseif ($job->status === 'test_succeeded')
        <p>Your messages have been migrated successfully.</p>
    @elseif ($job->status === 'test_failed')
        <p>We’re reviewing your migration. No action is needed unless we contact you.</p>
    @elseif ($job->status === 'queued')
        <h2>Queued in test mode</h2>
        <p>{{ $providers[$job->mock_provider] }} test authorization recorded. This request will not transfer mail.</p>
    @endif
    </div>
@endsection
