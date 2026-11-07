<div class="form-field">
    <label for="destination-host">IMAP server hostname</label>
    @php($hostValue = old('host', $defaultHost ?? ''))
    <input id="destination-host" name="host" type="text" maxlength="253" value="{{ is_string($hostValue) ? $hostValue : '' }}"
        placeholder="imap.example.com" autocomplete="off" autocapitalize="none" spellcheck="false" @required($required ?? false)>
    <p class="field-hint">Use a public IMAP server with TLS on port 993.</p>
    @error('host')<p class="field-error" role="alert">{{ $message }}</p>@enderror
</div>
<div class="form-field">
    <label for="destination-login">Account username</label>
    @php($loginValue = old('login', $defaultLogin ?? ''))
    <input id="destination-login" name="login" type="text" maxlength="254" value="{{ is_string($loginValue) ? $loginValue : '' }}"
        autocomplete="username" autocapitalize="none" spellcheck="false" @required($required ?? false)>
    @error('login')<p class="field-error" role="alert">{{ $message }}</p>@enderror
</div>
<div class="form-field">
    <label for="destination-password">IMAP password</label>
    <input id="destination-password" name="password" type="password" maxlength="1024" autocomplete="new-password" @required($required ?? false)>
    @error('password')<p class="field-error" role="alert">{{ $message }}</p>@enderror
</div>
