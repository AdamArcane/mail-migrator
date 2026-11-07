@php
    $fresh = $job->google_authorized_email && $job->google_token_expires_at
        && \Illuminate\Support\Carbon::parse($job->google_token_expires_at)->gt(now()->addMinutes(5));
@endphp

@if ($job->status === 'awaiting_start' && $fresh)
    <section class="notice notice-success" aria-labelledby="google-status">
        <p class="notice-label">✓ Google mailbox connected</p>
        <h2 id="google-status">Waiting for operator approval</h2>
        <p>You're done. An Arcane Tech operator will start the migration.</p>
    </section>
@else
    @if ($job->status === 'awaiting_start')
        <section class="notice notice-action" aria-labelledby="google-status">
            <h2 id="google-status">Reconnect your Google mailbox</h2>
            <p>Reconnect to confirm your Google mailbox so the operator can start the migration.</p>
        </section>
    @else
        <h2>Connect your Google mailbox</h2>
        <p>Authorize your Google mailbox in a new tab. An operator will start the copy after you connect.</p>
    @endif

    @if (isset($invite))
        <a class="button" href="{{ $invite }}" target="_blank" rel="noopener noreferrer">
            {{ $job->status === 'awaiting_start' ? 'Reconnect Google mailbox' : 'Open invitation in a new tab' }}
        </a>
        <p><a href="{{ $refresh }}" target="_self">Refresh status after authorization</a></p>
    @else
        <form method="post" action="{{ route('google.start', ['id' => $job->id], false) }}" target="_blank" rel="noopener">
            @csrf
            <button type="submit">{{ $job->status === 'awaiting_start' ? 'Reconnect Google mailbox' : 'Authorize Google mailbox' }} (opens in a new tab)</button>
        </form>
    @endif
@endif
