@extends('admin-settings')
@section('title', 'Source Providers')
@section('settings-content')
<div class="operator-flow settings-flow">
    <div class="page-heading">
        <div><h2>Source Providers</h2><p>Choose which connection options recipients see on their invitations.</p></div>
        <div class="form-actions">
            <a class="button" href="{{ route('admin.sources.imap.new', absolute: false) }}">Add IMAP provider</a>
            <a class="button" href="{{ route('admin.sources.custom-oauth.new', absolute: false) }}">Add OAuth provider</a>
        </div>
    </div>
    @if(session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
    <div class="operator-card table-wrap">
        <table aria-label="Source providers">
            <thead><tr><th scope="col">Provider</th><th scope="col">Connection</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
            <tbody>
                @foreach($providers as $provider => $settings)
                    <tr>
                        <th scope="row">{{ $settings['label'] }}</th>
                        <td>OAuth</td>
                        <td><span class="status-pill status-pill--{{ $settings['available'] ? 'ready' : 'neutral' }}">{{ $settings['available'] ? 'Available' : 'Unavailable' }}</span>
                            <span class="settings-table-detail">{{ $settings['saved'] ? 'Saved settings' : ($settings['environment_secret'] ? 'Server environment settings' : 'No client secret configured') }}</span></td>
                        <td><a href="{{ route('admin.sources.oauth.edit', ['provider' => $provider], false) }}" aria-label="Edit {{ $settings['label'] }}">Edit</a></td>
                    </tr>
                @endforeach
                @foreach($customOAuthProfiles as $profile)
                    <tr>
                        <th scope="row">{{ $profile->name }}<span class="settings-table-detail">{{ $profile->host }}</span></th>
                        <td>OAuth over IMAP</td>
                        <td><span class="status-pill status-pill--{{ $profile->enabled && $customOAuthAvailable ? 'ready' : 'neutral' }}">{{ $profile->enabled ? ($customOAuthAvailable ? 'Available' : 'Unavailable') : 'Disabled' }}</span></td>
                        <td><a href="{{ route('admin.sources.custom-oauth.edit', ['id' => $profile->id], false) }}" aria-label="Edit {{ $profile->name }}">Edit</a></td>
                    </tr>
                @endforeach
                @foreach($imapProfiles as $profile)
                    <tr>
                        <th scope="row">{{ $profile->name }}<span class="settings-table-detail">{{ $profile->host }}</span></th>
                        <td>{{ strtoupper($profile->security) }} · {{ \App\Support\ImapEndpoint::port($profile->security) }}</td>
                        <td><span class="status-pill status-pill--{{ $profile->enabled && $imapAvailable ? 'ready' : 'neutral' }}">{{ $profile->enabled ? ($imapAvailable ? 'Available' : 'Requires HTTPS') : 'Disabled' }}</span></td>
                        <td><a href="{{ route('admin.sources.imap.edit', ['id' => $profile->id], false) }}" aria-label="Edit {{ $profile->name }}">Edit</a></td>
                    </tr>
                @endforeach
                <tr>
                    <th scope="row">{{ \App\Support\SupportedSourceProviders::GENERIC_IMAP }}</th>
                    <td>Recipient enters server settings</td>
                    <td><span class="status-pill status-pill--{{ $imapAvailable ? 'ready' : 'neutral' }}">{{ $imapAvailable ? 'Available' : 'Requires HTTPS' }}</span></td>
                    <td><a href="{{ route('admin.sources.imap.fallback', absolute: false) }}" aria-label="Edit Other email (IMAP) instructions">Edit instructions</a></td>
                </tr>
            </tbody>
        </table>
    </div>
    @if($imapProfiles->hasPages())
        <nav class="pagination" aria-label="Custom IMAP provider pages">
            @if($imapProfiles->previousPageUrl())<a href="{{ $imapProfiles->previousPageUrl() }}">Previous</a>@endif
            <span>Page {{ $imapProfiles->currentPage() }} of {{ $imapProfiles->lastPage() }}</span>
            @if($imapProfiles->nextPageUrl())<a href="{{ $imapProfiles->nextPageUrl() }}">Next</a>@endif
        </nav>
    @endif
</div>
@endsection
