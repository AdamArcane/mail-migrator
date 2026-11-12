@extends('operator-layout')
@section('title', isset($context['saved']) ? 'Edit mailbox' : 'Connect a mailbox')
@section('workspace-section', $context['target'] === 'saved' ? 'destinations' : '')
@section('body-class', 'operator-ui')
@if (isset($context['saved']))
    @push('scripts')<script src="/mailbox-provider.js" defer></script>@endpush
@endif
@section('content')
<div class="operator-flow">
    <div class="page-heading">
        <div>
            <h1>{{ match ($context['target']) { 'destination' => $expected ? 'Reconnect destination mailbox' : 'Connect destination mailbox', 'saved' => isset($context['saved']) ? 'Edit mailbox' : 'Add a mailbox', 'source' => 'Reconnect source mailbox', default => 'Connect source mailbox' } }}</h1>
            @if (isset($context['saved']))
                <p>{{ $expected->login }} · {{ $expected->host }} · {{ $expected->provider === 'imap' ? strtoupper($expected->security) : $expected->label }}</p>
            @endif
        </div>
    </div>
    <section class="operator-card form-card">
        @if (session('operator_mailbox_error'))<p class="field-error" role="alert">{{ session('operator_mailbox_error') }}</p>@endif
        @error('connection')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        @if (isset($context['saved']) && ! $account && ! isset($context['oauth']))
            <form method="post" action="{{ route('operator.mailbox.connect', ['flow' => $flow], false) }}" data-mailbox-provider-form data-current-provider="{{ $expected->provider_option }}">
                @csrf
                @if ($canRename)
                    @include('mailbox-display-name', ['displayName' => array_key_exists('display_name', $context['name_update'] ?? []) ? $context['name_update']['display_name'] : $expected->display_name])
                @endif
                <div class="form-field">
                    <label for="mailbox-provider">Provider</label>
                    <select id="mailbox-provider" name="provider">
                        @foreach ($providers as $key => $label)
                            <option value="{{ $key }}" @selected($provider === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <fieldset class="mailbox-provider-fields" data-imap-fields @if ($provider !== 'imap' && ! $profile) hidden disabled @endif>
                    @include('destination-fields', [
                        'required' => true, 'passwordRequired' => false, 'showSecurity' => true,
                        'defaultHost' => $expected->host, 'defaultLogin' => $expected->login,
                        'defaultSecurity' => $expected->security,
                        'passwordHint' => $expected->provider === 'imap'
                            ? 'Leave blank to keep the saved password for the current provider.'
                            : 'Enter the password for this IMAP account.',
                        'editProvider' => $provider,
                    ])
                </fieldset>
                <div data-oauth-reconnect @if ($provider === 'imap' || $profile || $provider !== $expected->provider_option) hidden @endif>
                    <label class="source-option-label">
                        <input type="checkbox" name="reconnect" value="1">
                        <span>Reconnect with {{ $expected->label }}</span>
                    </label>
                </div>
                <div class="form-actions">
                    <button type="submit">Save</button>
                    <a href="{{ $returnUrl }}">Cancel</a>
                </div>
            </form>
        @elseif ($account)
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
                    @if ($canName)
                        @include('mailbox-display-name')
                    @endif
                    <div class="form-actions"><button type="submit">{{ isset($context['saved']) ? 'Save' : ($context['target'] === 'saved' ? 'Save mailbox' : 'Use this mailbox') }}</button></div>
                @endif
            </form>
            @if (! isset($context['saved']) || ! $canSave)
                <form method="post" action="{{ route('operator.mailbox.connect', ['flow' => $flow], false) }}">
                    @csrf
                    @if (isset($context['saved']))<input type="hidden" name="reconnect" value="1">@endif
                    <input type="hidden" name="provider" value="{{ $account->provider }}">
                    <div class="form-actions"><button class="button button-secondary" type="submit">Sign in again</button></div>
                </form>
            @endif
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
                    @if ($canName)
                        @include('mailbox-display-name')
                    @endif
                    <div class="form-actions"><button type="submit">Verify and {{ $context['target'] === 'saved' ? 'save' : 'connect' }} mailbox</button></div>
                @else
                    <p>Connect {{ $expected->login ?? $providers[$provider] }} through your provider.</p>
                    <div class="form-actions"><button type="submit">Sign in with {{ $providers[$provider] }}</button></div>
                @endif
            </form>
        @endif
        @if (! isset($context['saved']) || $account || isset($context['oauth']))
            <div class="form-actions"><a href="{{ $returnUrl }}">Cancel</a></div>
        @endif
    </section>
</div>
@endsection
