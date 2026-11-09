@extends('migration-layout')
@section('title', 'Connect IMAP mailbox')
@section('content')
    <p class="eyebrow">CONNECT YOUR MAILBOX</p>
    <h1>{{ $profileName ? 'Connect your '.$profileName.' mailbox' : 'Connect your IMAP mailbox' }}</h1>
    <p>{{ $connection->imap_profile_id ? 'Enter your mailbox username and password.' : 'Enter the IMAP settings from your current email provider.' }} This only checks the connection. Arcane Tech must review and approve the migration before any messages are copied.</p>
    @if ($providerInstructions)
        <section class="provider-instructions" aria-label="Connection instructions">
            <h2>Before connecting</h2>
            {!! \App\Support\SourceProviderInstructions::render($providerInstructions) !!}
        </section>
    @endif
    @if ($retryScope)
        <p>Resume the original mailbox: <strong>{{ $retryScope['source'] }}</strong> on <strong>{{ $retryScope['source_host'] }}</strong>. Enter its current password below.</p>
    @endif
    @error('source_connection')<p class="notice notice-action" role="alert">{{ $message }}</p>@enderror
    <form class="recipient-form" method="post" action="{{ route('imap.save', ['id' => $id], false) }}">
        @csrf
        <input type="hidden" name="connection_nonce" value="{{ $nonce }}">
        @if ($retryScope)
            <p>Connection: {{ strtoupper($retryScope['source_security']) }} · Port {{ $retryScope['source_port'] }}</p>
        @elseif (!$connection->imap_profile_id)
            <div class="form-field">
                <label for="source-host">IMAP server</label>
                <input id="source-host" name="source_host" value="{{ old('source_host', $connection->imap_host) }}" placeholder="imap.example.com" required autocomplete="off" maxlength="253">
                @error('source_host')<p role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="form-field">
                <label for="source-security">Connection type</label>
                <select id="source-security" name="source_security" required>
                    <option value="tls" @selected(old('source_security', $connection->imap_security ?? 'tls') === 'tls')>TLS — usually port 993</option>
                    <option value="starttls" @selected(old('source_security', $connection->imap_security) === 'starttls')>STARTTLS — port 143</option>
                </select>
                @error('source_security')<p role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="form-field">
                <label for="source-port">Port</label>
                <input id="source-port" type="number" name="source_port" value="{{ old('source_port', $connection->imap_port ?? 993) }}" min="1" max="65535" required>
                @error('source_port')<p role="alert">{{ $message }}</p>@enderror
            </div>
        @endif
        @unless ($retryScope)
            <div class="form-field">
                <label for="source-login">Username or email address</label>
                <input id="source-login" name="source_login" value="{{ old('source_login', $connection->imap_login) }}" required autocomplete="username" maxlength="254" spellcheck="false">
                <p>Use the exact username your provider gives you.</p>
                @error('source_login')<p role="alert">{{ $message }}</p>@enderror
            </div>
        @endunless
        <div class="form-field">
            <label for="source-password">Password or app password</label>
            <input id="source-password" type="password" name="source_password" required autocomplete="current-password" maxlength="1024">
            <p>Your provider may require an app password when two-step verification is enabled. Your password is encrypted and will not be shown again.</p>
            @error('source_password')<p role="alert">{{ $message }}</p>@enderror
        </div>
        <p>Only encrypted connections with a valid server certificate are supported.</p>
        <button type="submit">Check and connect mailbox</button>
    </form>
    <p><a href="{{ route('migration.status', ['id' => $id], false) }}">Back to invitation</a></p>
@endsection
