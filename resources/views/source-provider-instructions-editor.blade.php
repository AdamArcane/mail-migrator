<section class="operator-card form-card source-instructions-editor" aria-labelledby="source-instructions-heading">
    <h2 id="source-instructions-heading">{{ $instructionsTitle ?? 'Recipient connection instructions' }}</h2>
    <p>Show provider-specific guidance when recipients choose and connect this source. You can include steps and links.</p>
    <form method="post" action="{{ route('admin.sources.instructions.save', ['provider' => $instructionsProvider], false) }}"
        data-markdown-editor data-preview-url="{{ route('admin.sources.instructions.preview', absolute: false) }}">
        @csrf
        <div class="markdown-editor-toolbar" role="group" aria-label="Markdown formatting">
            <button type="button" class="button button-secondary" data-markdown-format="bold" aria-label="Bold selected text">Bold</button>
            <button type="button" class="button button-secondary" data-markdown-format="link" aria-label="Insert link">Link</button>
            <button type="button" class="button button-secondary" data-markdown-format="list" aria-label="Insert list item">List</button>
            <button type="button" class="button button-secondary" data-markdown-preview>Preview</button>
            <button type="button" class="button button-secondary" data-markdown-edit hidden>Edit</button>
        </div>
        <div class="form-field" data-markdown-input>
            <label for="source-instructions">Instructions (Markdown)</label>
            <textarea id="source-instructions" name="instructions" rows="10" maxlength="{{ \App\Support\SourceProviderInstructions::MAX_LENGTH }}" spellcheck="true" placeholder="For example: Create an app password in your provider's account settings, then enter it here.">{{ old('instructions', $instructionsMarkdown) }}</textarea>
            <p class="field-hint">Use **bold**, lists, and [links](https://example.com). Leave blank to remove instructions. Up to 10,000 characters.</p>
            @error('instructions')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="markdown-preview" data-markdown-output hidden aria-live="polite"></div>
        <p class="field-error" data-markdown-error role="alert" hidden></p>
        <button class="button" type="submit">Save instructions</button>
    </form>
</section>
<script src="/source-instructions-editor.js" defer></script>
