@php
    $fresh = \App\Support\SourceMailbox::matches($job->expected_source_email, $job->google_authorized_email) && $job->google_token_expires_at
        && \Illuminate\Support\Carbon::parse($job->google_token_expires_at)->gt(now()->addMinutes(5));
@endphp

@if ($job->status === 'test_requested')
    <section class="notice notice-success" aria-labelledby="google-status">
        <h2 id="google-status">Migration queued</h2>
        <p>The operator has approved this migration. It will start shortly.</p>
    </section>
@elseif ($job->status === 'awaiting_start' && $fresh)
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
        <p>Choose a supported provider, then select the mailbox you want to migrate. An operator will review the connected account before starting.</p>
    @endif

@endif

@if (in_array($job->status, ['awaiting_authorization', 'awaiting_start', 'test_requested'], true))
    @if ($job->status === 'test_requested')
        <p>Reconnecting removes this request from the queue. An operator must approve it again before it can start.</p>
    @elseif ($fresh)
        <p>You can reconnect to choose a different Google mailbox until the migration starts.</p>
    @endif
    @if (isset($invite))
        <a class="button" href="{{ $invite }}" target="_blank" rel="noopener noreferrer">
            {{ $job->status !== 'awaiting_authorization' ? 'Reconnect Google mailbox' : 'Open invitation in a new tab' }}
        </a>
        <p><a href="{{ $refresh }}" target="_self">Refresh status after authorization</a></p>
    @else
        <form method="post" action="{{ route('migration.provider.authorize', ['id' => $job->id], false) }}" target="_blank" rel="noopener">
            @csrf
            <div class="form-field">
                <label for="source-provider">Source provider</label>
                <select id="source-provider" name="provider" required>
                    @foreach ($supportedProviders ?? \App\Support\SupportedSourceProviders::labels() as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit">{{ $job->status !== 'awaiting_authorization' ? 'Reconnect Google mailbox' : 'Authorize Google mailbox' }} (opens in a new tab)</button>
        </form>
    @endif
@endif
