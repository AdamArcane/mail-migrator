@pushOnce('styles')
    <link rel="stylesheet" href="/vendor/milkdown-crepe/editor.css">
@endPushOnce

<section class="operator-card form-card source-instructions-editor" aria-labelledby="source-instructions-heading">
    <h2 id="source-instructions-heading">{{ $instructionsTitle ?? 'Recipient connection instructions' }}</h2>
    <p>Show provider-specific guidance when recipients choose and connect this source. You can include steps and links.</p>
    <form method="post" action="{{ route('admin.sources.instructions.save', ['provider' => $instructionsProvider], false) }}"
        data-markdown-editor data-preview-url="{{ route('admin.sources.instructions.preview', absolute: false) }}">
        @csrf
        <div class="form-field" data-markdown-input>
            <div class="markdown-field-heading">
                <label id="source-instructions-label" for="source-instructions">Instructions (Markdown)</label>
                <button type="button" class="button button-secondary" data-markdown-mode hidden>Visual editor</button>
            </div>
            <div data-markdown-visual hidden></div>
            <textarea id="source-instructions" name="instructions" rows="10" maxlength="{{ \App\Support\SourceProviderInstructions::MAX_LENGTH }}" aria-describedby="source-instructions-hint" spellcheck="true" placeholder="For example: Create an app password in your provider's account settings, then enter it here.">{{ old('instructions', $instructionsMarkdown) }}</textarea>
            <p class="field-hint" id="source-instructions-hint">Leave blank to remove instructions. Up to 10,000 characters.</p>
            @error('instructions')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="markdown-preview" data-markdown-output hidden aria-live="polite"></div>
        <p class="field-error" data-markdown-error role="alert" hidden></p>
        <div class="form-actions">
            <button class="button" type="submit">Save instructions</button>
            <button type="button" class="button button-secondary" data-markdown-preview hidden>Preview</button>
            <button type="button" class="button button-secondary" data-markdown-edit hidden>Edit</button>
        </div>
    </form>
</section>
@once
    <script type="module" src="/source-instructions-editor.js"></script>
@endonce
