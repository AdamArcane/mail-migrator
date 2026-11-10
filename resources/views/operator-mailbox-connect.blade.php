@extends('operator-layout')
@section('title', 'Connect a mailbox')
@section('body-class', 'operator-ui')
@section('content')
<div class="operator-flow">
    <div class="page-heading">
        <h1>{{ match ($context['target']) { 'destination' => $expected ? 'Reconnect destination mailbox' : 'Connect destination mailbox', 'saved' => isset($context['saved']) ? 'Reconnect mailbox' : 'Add a mailbox', 'source' => 'Reconnect source mailbox', default => 'Connect source mailbox' } }}</h1>
    </div>
    <section class="operator-card form-card">
        @if (session('operator_mailbox_error'))<p class="field-error" role="alert">{{ session('operator_mailbox_error') }}</p>@endif
        @error('connection')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        @if ($account)
            <p><strong>{{ $account->login }}</strong> · {{ $account->host }}</p>
            <form method="post" action="{{ route('operator.mailbox.confirm', ['flow' => $flow], false) }}">
                @csrf
                @if ($context['target'] !== 'saved' && $canSave)
                    <label><input type="checkbox" name="save_mailbox" value="1"> Save to Mailboxes for future migrations</label>
                @elseif (! $canSave)
                    <p class="field-hint">{{ $context['target'] === 'saved'
                        ? 'This provider did not grant renewable access. Sign in again and grant access to save this mailbox.'
                        : 'This provider did not grant renewable access. The connection can only be used for this migration.' }}</p>
                @endif
                @if ($context['target'] !== 'saved' || $canSave)
                    <div class="form-actions"><button type="submit">{{ $context['target'] === 'saved' ? 'Save mailbox' : 'Use this mailbox' }}</button></div>
                @endif
            </form>
            <form method="post" action="{{ route('operator.mailbox.connect', ['flow' => $flow], false) }}">
                @csrf
                <input type="hidden" name="provider" value="{{ $account->provider }}">
                <div class="form-actions"><button class="button button-secondary" type="submit">Sign in again</button></div>
            </form>
        @elseif (isset($context['oauth']))
            <p>Sign in with {{ $providers[$context['oauth']['provider']] ?? 'your provider' }} and grant mail access.</p>
            <a class="button" href="{{ $context['oauth']['url'] }}" rel="noreferrer">Continue to provider</a>
        @elseif ($provider === null && $expected !== null)
            <p role="alert">This provider is unavailable. Check the provider settings before reconnecting.</p>
        @elseif ($provider === null)
            <form method="get" action="{{ route('operator.mailbox.form', ['flow' => $flow], false) }}">
                <div class="form-field">
                    <label for="mailbox-provider">Provider</label>
                    <select id="mailbox-provider" name="provider" required>
                        <option value="">Choose a provider</option>
                        @foreach ($providers as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-actions"><button type="submit">Continue</button></div>
            </form>
        @else
            <form method="post" action="{{ route('operator.mailbox.connect', ['flow' => $flow], false) }}">
                @csrf
                <input type="hidden" name="provider" value="{{ $provider }}">
                @if ($provider === 'imap' || $profile)
                    @if ($expected)
                        <p><strong>{{ $expected->login }}</strong> · {{ $expected->host }} · {{ strtoupper($expected->security) }}</p>
                    @elseif ($profile)
                        <p><strong>{{ $profile->name }}</strong> · {{ $profile->host }} · {{ strtoupper($profile->security) }}</p>
                    @endif
                    @include('destination-fields', ['required' => true, 'fixedHost' => $expected || $profile, 'fixedLogin' => (bool) $expected, 'showSecurity' => ! $expected && ! $profile])
                    @if ($context['target'] !== 'saved')
                        <label><input type="checkbox" name="save_mailbox" value="1" @checked(old('save_mailbox') === '1')> Save to Mailboxes for future migrations</label>
                    @endif
                    <div class="form-actions"><button type="submit">Verify and {{ $context['target'] === 'saved' ? 'save' : 'connect' }} mailbox</button></div>
                @else
                    <p>Connect {{ $expected->login ?? $providers[$provider] }} through your provider.</p>
                    <div class="form-actions"><button type="submit">Sign in with {{ $providers[$provider] }}</button></div>
                @endif
            </form>
        @endif
        <div class="form-actions"><a href="{{ $returnUrl }}">Cancel</a></div>
    </section>
</div>
@endsection
