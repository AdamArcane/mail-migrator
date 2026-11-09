@php
    $key = $profile?->id ?? 'new';
    $bag = $errors->getBag($profile ? 'imap'.$profile->id : 'imapCreate');
@endphp
@if($bag->any())
    <div class="notice notice-action" role="alert"><ul>
        @foreach($bag->all() as $message)<li>{{ $message }}</li>@endforeach
    </ul></div>
@endif
<form method="post" action="{{ route('admin.sources.imap.save', ['id' => $profile?->id], false) }}">
    @csrf
    <div class="form-field">
        <label for="imap-name-{{ $key }}">Display name</label>
        <input id="imap-name-{{ $key }}" name="name" value="{{ $bag->any() ? old('name') : $profile?->name }}" maxlength="120" required>
    </div>
    <div class="form-field">
        <label for="imap-host-{{ $key }}">IMAP server</label>
        <input id="imap-host-{{ $key }}" name="host" value="{{ $bag->any() ? old('host') : $profile?->host }}" placeholder="imap.example.com" maxlength="253" required>
    </div>
    <div class="form-field">
        <label for="imap-security-{{ $key }}">Connection type</label>
        @php($security = $bag->any() ? old('security') : ($profile?->security ?? 'tls'))
        <select id="imap-security-{{ $key }}" name="security">
            <option value="tls" @selected($security === 'tls')>TLS · Port 993</option>
            <option value="starttls" @selected($security === 'starttls')>STARTTLS · Port 143</option>
        </select>
    </div>
    <div class="form-field folder-options">
        <input type="hidden" name="enabled" value="0">
        <label><input type="checkbox" name="enabled" value="1" @checked($bag->any() ? old('enabled') : ($profile?->enabled ?? true))> Show on new connections</label>
    </div>
    <button class="button" type="submit">{{ $profile ? 'Save IMAP provider' : 'Add IMAP provider' }}</button>
</form>
