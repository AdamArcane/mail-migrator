@unless($fixedHost ?? false)
@if (isset($editProvider))
<fieldset class="mailbox-provider-fields" data-generic-imap @if ($editProvider !== 'imap') hidden disabled @endif>
@endif
<div class="form-field">
    <label for="destination-host">IMAP server hostname</label>
    @php($hostValue = old('host', $defaultHost ?? ''))
    <input id="destination-host" name="host" type="text" maxlength="253" value="{{ is_string($hostValue) ? $hostValue : '' }}"
        placeholder="imap.example.com" autocomplete="off" autocapitalize="none" spellcheck="false" @required($required ?? false)>
    <p class="field-hint">Use a public IMAP server.</p>
    @error('host')<p class="field-error" role="alert">{{ $message }}</p>@enderror
</div>
@endunless
@if ($showSecurity ?? false)
    <div class="form-field">
        <label for="mailbox-security">Connection security</label>
        <select id="mailbox-security" name="security">
            <option value="tls" @selected(old('security', $defaultSecurity ?? 'tls') === 'tls')>TLS · Port 993</option>
            <option value="starttls" @selected(old('security', $defaultSecurity ?? 'tls') === 'starttls')>STARTTLS · Port 143</option>
        </select>
        @error('security')<p class="field-error" role="alert">{{ $message }}</p>@enderror
    </div>
@endif
@if (isset($editProvider))
</fieldset>
@endif
@unless($fixedLogin ?? false)
<div class="form-field">
    <label for="destination-login">Account username</label>
    @php($loginValue = old('login', $defaultLogin ?? ''))
    <input id="destination-login" name="login" type="text" maxlength="254" value="{{ is_string($loginValue) ? $loginValue : '' }}"
        autocomplete="username" autocapitalize="none" spellcheck="false" @required($required ?? false)>
    @error('login')<p class="field-error" role="alert">{{ $message }}</p>@enderror
</div>
@endunless
<div class="form-field">
    <label for="destination-password">IMAP password</label>
    <input id="destination-password" name="password" type="password" maxlength="1024" autocomplete="new-password" @required($passwordRequired ?? $required ?? false)>
    @if (isset($passwordHint))<p class="field-hint">{{ $passwordHint }}</p>@endif
    @error('password')<p class="field-error" role="alert">{{ $message }}</p>@enderror
</div>
