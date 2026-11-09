@extends('admin-settings')
@section('title', 'OAuth')
@section('settings-content')
<div class="operator-flow settings-flow">
    <div class="page-heading"><div><h2>OAuth</h2><p>Configure the apps recipients use to connect their source mailboxes.</p></div></div>
    @if(session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
    @foreach($providers as $provider => $settings)
        @php($bag = $errors->getBag($provider))
        <section class="operator-card form-card settings-section" aria-labelledby="{{ $provider }}-heading">
            <h2 id="{{ $provider }}-heading">{{ $settings['label'] }}</h2>
            <p>{{ $settings['saved'] ? 'Using saved settings.' : ($settings['environment_secret'] ? 'Using server environment settings.' : 'No client secret configured.') }}</p>
            <p>Redirect URI <code>{{ $settings['callback'] }}</code></p>
            @if($bag->any())
                <div class="notice notice-action" role="alert"><ul>
                    @foreach($bag->all() as $message)<li>{{ $message }}</li>@endforeach
                </ul></div>
            @endif
            <form method="post" action="{{ route('admin.oauth.save', ['provider' => $provider], false) }}">
                @csrf
                @if($provider === 'microsoft')
                    <div class="form-field">
                        <label for="{{ $provider }}-tenant">Tenant ID</label>
                        <input id="{{ $provider }}-tenant" name="tenant_id" value="{{ $bag->any() ? old('tenant_id') : $settings['tenant_id'] }}" required>
                    </div>
                @endif
                <div class="form-field">
                    <label for="{{ $provider }}-client">Client ID</label>
                    <input id="{{ $provider }}-client" name="client_id" value="{{ $bag->any() ? old('client_id') : $settings['client_id'] }}" required>
                </div>
                <div class="form-field">
                    <label for="{{ $provider }}-secret">Client secret</label>
                    <input id="{{ $provider }}-secret" name="oauth_client_secret" type="password" autocomplete="new-password" @required(!$settings['saved'])>
                    @if($settings['saved'])<p class="field-hint">Leave blank to keep the saved secret for the same client.</p>@endif
                </div>
                <p class="field-hint">Changing the client or tenant can require recipients to reconnect.</p>
                <button class="button" type="submit">Save {{ $settings['label'] }}</button>
            </form>
        </section>
    @endforeach
</div>
@endsection
