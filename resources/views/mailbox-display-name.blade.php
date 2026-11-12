<div class="form-field">
    <label for="mailbox-display-name">Display name (optional)</label>
    <input id="mailbox-display-name" name="display_name" type="text" maxlength="120" value="{{ old('display_name', $displayName ?? '') }}">
    @error('display_name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
</div>
