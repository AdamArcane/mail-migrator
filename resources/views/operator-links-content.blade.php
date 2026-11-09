<div class="operator-links-content">
    <p><strong>Source mailbox:</strong> {{ $sourceEmail ?? 'Chosen by the recipient during authorization' }}</p>
    <div class="form-field">
        <label for="invite-url">Direct invitation URL</label>
        <p class="field-hint">Send this link to the recipient.</p>
        <div class="copy-field">
            <input id="invite-url" type="url" readonly value="{{ $invite }}">
            <button class="icon-label" type="button" data-copy="invite-url"><x-tabler-icon name="copy" />Copy direct URL</button>
        </div>
    </div>
    <div class="form-field">
        <label for="embed-url">Portal iframe URL</label>
        <p class="field-hint">Use this link in a portal iframe block, including SuiteDash.</p>
        <div class="copy-field">
            <input id="embed-url" type="url" readonly value="{{ $embed }}">
            <button class="icon-label" type="button" data-copy="embed-url"><x-tabler-icon name="copy" />Copy iframe URL</button>
        </div>
    </div>
    <p class="field-hint">Both links expire seven days after the invitation was created.</p>
    <p id="copy-status" role="status"></p>
</div>
