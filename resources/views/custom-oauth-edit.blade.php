@extends('admin-settings')
@section('title', $profile ? 'Edit OAuth provider' : 'Add OAuth provider')
@section('settings-content')
<div class="operator-flow settings-flow">
    <a class="back-link" href="{{ route('admin.sources', absolute: false) }}">← Source Providers</a>
    <section class="operator-card form-card">
        <h2>{{ $profile ? 'Edit '.$profile->name : 'Add custom OAuth provider' }}</h2>
        <p>The provider must support OpenID Connect, authorization code with PKCE, and XOAUTH2 for IMAP over TLS on port 993.</p>
        @if($profile)
            <p>Redirect URI <code>{{ \App\Support\CustomOAuthSource::callbackUrl($profile) }}</code></p>
        @else
            <p>Save the provider to get its redirect URI and add recipient connection instructions. Register that URI with the provider before enabling it.</p>
        @endif
        @if(session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
        @if($errors->any())
            <div class="notice notice-action" role="alert"><ul>
                @foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
            </ul></div>
        @endif
        <form method="post" action="{{ route('admin.sources.custom-oauth.save', ['id' => $profile?->id], false) }}">
            @csrf
            <div class="form-field">
                <label for="oauth-name">Display name</label>
                <input id="oauth-name" name="name" value="{{ old('name', $profile?->name) }}" maxlength="120" required>
            </div>
            @foreach(['issuer' => 'Issuer URL', 'authorize_url' => 'Authorization URL', 'token_url' => 'Token URL', 'userinfo_url' => 'UserInfo URL', 'client_id' => 'Client ID', 'scopes' => 'Mail and renewal scopes', 'host' => 'IMAP server'] as $key => $label)
                <div class="form-field">
                    <label for="oauth-{{ $key }}">{{ $label }}</label>
                    <input id="oauth-{{ $key }}" name="{{ $key }}" value="{{ $profile ? $profile->$key : old($key) }}" @if($profile) readonly @else required @endif>
                    @if($key === 'scopes')<p class="field-hint">Separate scopes with spaces. The app adds openid and email.</p>@endif
                    @if($key === 'userinfo_url')<p class="field-hint">The provider must return a verified email address that matches the IMAP login.</p>@endif
                </div>
            @endforeach
            <div class="form-field">
                <label for="oauth-secret">Client secret</label>
                <input id="oauth-secret" type="password" name="oauth_client_secret" autocomplete="new-password" @required(!$profile)>
                @if($profile)<p class="field-hint">Leave blank to keep the saved secret.</p>@endif
            </div>
            <div class="form-field folder-options">
                <input type="hidden" name="enabled" value="0">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $profile?->enabled ?? false))> Show on new connections</label>
            </div>
            @if($profile)<p class="field-hint">To change endpoints, scopes, or client ID, add a new provider so existing connections retain their settings.</p>@endif
            <button class="button" type="submit">Save OAuth provider</button>
        </form>
    </section>
    @if ($profile)
        @include('source-provider-instructions-editor', ['instructionsProvider' => 'oauth-'.$profile->id, 'instructionsMarkdown' => $instructions])
    @endif
</div>
@endsection
