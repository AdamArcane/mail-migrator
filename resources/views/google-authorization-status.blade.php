@php
    $retrySource = $retrySource ?? null;
    $recipientStatus = \App\Support\RecipientStatus::for($job);
    $selectedProvider = isset($job->imap_profile_id) ? 'imap-'.$job->imap_profile_id : $job->source_provider;
    $instructionProviders = $retrySource ? [$selectedProvider => \App\Support\SourceConnection::label($job)] : $supportedProviders;
    $changeable = $recipientStatus['connected'] && $retrySource === null
        && in_array($job->status, ['awaiting_start', 'test_requested', 'preflight_requested', 'preflight_ready', 'preflight_failed'], true);
@endphp
@if ($recipientStatus['needs_connection'] || $changeable)
    @if ($changeable)
        <details>
            <summary>Change connected mailbox</summary>
            <p>Reconnect {{ \App\Support\SourceConnection::label($job) }} mailbox to choose another account. This removes any queued approval. Arcane Tech must review the new connection before copying.</p>
    @endif
    @if ($retrySource && $recipientStatus['needs_connection'])
        <h3>Reconnect to resume your migration</h3>
        <p>Reconnect <strong>{{ $retrySource }}</strong>. This migration resumes the same mailbox, destination and folders.</p>
    @endif
    <form method="post" action="{{ route('migration.provider.authorize', ['id' => $job->id], false) }}">
        @csrf
        @if ($retrySource)
            <input type="hidden" name="provider" value="{{ $job->source_provider }}">
        @elseif (count($supportedProviders) === 1)
            <p>Source provider: {{ reset($supportedProviders) }}</p>
            <input type="hidden" name="provider" value="{{ array_key_first($supportedProviders) }}">
        @else
            <div class="form-field">
                <label for="source-provider">Source provider</label>
                <select id="source-provider" name="provider" data-source-provider required>
                    @foreach ($supportedProviders as $key => $label)
                        <option value="{{ $key }}" @selected($key === $selectedProvider)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @foreach ($instructionProviders as $key => $label)
            @if (! empty($providerInstructions[$key]))
                <div class="provider-instructions" data-provider-instructions="{{ $key }}" @if ($key !== $selectedProvider && count($supportedProviders) > 1 && ! $retrySource) hidden @endif>
                    <h3>Before connecting {{ $label }}</h3>
                    {!! \App\Support\SourceProviderInstructions::render($providerInstructions[$key]) !!}
                </div>
            @endif
        @endforeach
        @if (\App\Support\MigrationFollowUpSettings::get()['retention_hours'] > 0)
            <p>Arcane Tech may keep mailbox access for a limited time after the migration so your operator can copy late arrivals.</p>
        @endif
        <button type="submit">{{ $changeable ? 'Change mailbox' : ($retrySource ? 'Reconnect '.\App\Support\SourceConnection::label($job).' mailbox' : 'Continue') }}</button>
    </form>
    @if ($changeable)</details>@endif
@endif
