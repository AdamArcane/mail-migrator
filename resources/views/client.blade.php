@extends('migration-layout')
@section('title', 'Mail migration invitation')
@section('content')
    <h1>Mail migration invitation</h1>
    <p>Staging for disposable test mailboxes. An operator starts each test copy.</p>
    <p>Request <code>{{ $job->id }}</code></p>

    @if (session('google_error'))
        <p role="alert">{{ session('google_error') }}</p>
    @endif

    @if ($job->google_oauth && in_array($job->status, ['awaiting_authorization', 'awaiting_start'], true))
        @if ($job->status === 'awaiting_start')
            <h2>Waiting for operator approval</h2>
            <p>Google test authorization was recorded. If it has expired, authorize again before the operator starts.</p>
        @else
            <h2>Waiting for Google authorization</h2>
        @endif
        <form method="post" action="{{ route('google.start', ['id' => $job->id], false) }}" target="_blank" rel="noopener">
            @csrf
            <button type="submit">Authorize the Google test mailbox (opens in a new tab)</button>
        </form>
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
        <h2>Test copy queued by operator</h2>
        <p>Refresh for updates.</p>
    @elseif ($job->status === 'test_running')
        <h2>Test copy running</h2>
        <p>The worker is checking the two test mailboxes and copying Arcane-IMAP-Test. Refresh for updates.</p>
    @elseif ($job->status === 'test_succeeded')
        <h2>Test copy complete</h2>
        <p>The rerun verified that no duplicate messages were added.</p>
    @elseif ($job->status === 'test_failed')
        <h2>Test copy could not be verified</h2>
        <p>The operator can review the worker result before starting another test.</p>
    @elseif ($job->status === 'queued')
        <h2>Queued in test mode</h2>
        <p>{{ $providers[$job->mock_provider] }} test authorization recorded. This request will not transfer mail.</p>
    @endif
@endsection
