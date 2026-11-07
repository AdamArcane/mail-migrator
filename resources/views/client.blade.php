@extends('migration-layout')
@section('title', 'Mail migration invitation')
@section('content')
    <h1>Mail migration invitation</h1>
    <p>An operator starts the migration after you authorize your mailbox.</p>
    <p>Request <code>{{ $job->id }}</code></p>
    @if ($job->google_oauth && $job->google_authorized_email)
        <p><strong>Connected mailbox:</strong> {{ $job->google_authorized_email }}</p>
    @endif

    @if (session('google_error'))
        <p role="alert">{{ session('google_error') }}</p>
    @endif

    @if ($job->google_oauth && in_array($job->status, ['awaiting_authorization', 'awaiting_start', 'test_requested'], true))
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
                <li><a target="_blank" rel="noopener noreferrer" href="{{ route('migration.consent', ['id' => $job->id, 'provider' => $key], false) }}">Simulate {{ $name }} authorization (opens in a new tab)</a></li>
            @endforeach
        </ul>
    @elseif ($job->status === 'awaiting_start')
        <h2>Waiting for operator approval</h2>
        <p>{{ $providers[$job->mock_provider] }} test authorization recorded.</p>
    @elseif ($job->status === 'test_requested')
        <h2>Migration queued</h2>
        <p>Refresh for updates.</p>
    @elseif ($job->status === 'test_running')
        <h2>Migration in progress</h2>
        <p>Your selected folders are being copied. Refresh for updates.</p>
    @elseif ($job->status === 'test_succeeded')
        <h2>Migration complete</h2>
        <p>The rerun verified that no duplicate messages were added.</p>
    @elseif ($job->status === 'test_failed')
        <h2>Migration needs review</h2>
        <p>An operator will review the result.</p>
    @elseif ($job->status === 'queued')
        <h2>Queued in test mode</h2>
        <p>{{ $providers[$job->mock_provider] }} test authorization recorded. This request will not transfer mail.</p>
    @endif
@endsection
