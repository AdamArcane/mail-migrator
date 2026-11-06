<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Arcane Tech Mail Migrator</title>
</head>
<body>
<main>
    <h1>Arcane Tech Mail Migrator</h1>
    <p>Test mode. Authorization is simulated and no mailbox data is accessed.</p>
    <p>Request <code>{{ $job->id }}</code></p>

    @if ($provider !== null)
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
    @elseif ($job->status === 'queued')
        <h2>Queued in test mode</h2>
        <p>{{ $providers[$job->mock_provider] }} test authorization recorded. This request will not transfer mail.</p>
    @endif
</main>
</body>
</html>
