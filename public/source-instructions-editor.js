const crepeModule = import('/vendor/milkdown-crepe/editor.js');

document.querySelectorAll('[data-markdown-editor]').forEach((form) => {
    const textarea = form.querySelector('textarea[name="instructions"]');
    const input = form.querySelector('[data-markdown-input]');
    const visual = form.querySelector('[data-markdown-visual]');
    const mode = form.querySelector('[data-markdown-mode]');
    const output = form.querySelector('[data-markdown-output]');
    const error = form.querySelector('[data-markdown-error]');
    const preview = form.querySelector('[data-markdown-preview]');
    const edit = form.querySelector('[data-markdown-edit]');

    let editor;
    let loadedSource;
    let initialMarkdown;

    const showError = (message) => {
        error.textContent = message;
        error.hidden = false;
    };

    const syncMarkdown = () => {
        if (!visual.hidden) {
            const markdown = editor.getMarkdown();
            // Preserve the original spelling and spacing when the visual content is untouched.
            textarea.value = markdown === initialMarkdown ? loadedSource : markdown;
        }
        return textarea.value;
    };

    const showVisual = () => {
        if (loadedSource !== textarea.value) {
            editor.setMarkdown(textarea.value);
            loadedSource = textarea.value;
            initialMarkdown = editor.getMarkdown();
        }
        visual.hidden = false;
        textarea.hidden = true;
        mode.textContent = 'Markdown source';
    };

    crepeModule.then(async ({ createMarkdownEditor }) => {
        editor = await createMarkdownEditor(visual, textarea);
        mode.hidden = false;
        if (document.activeElement !== textarea && output.hidden) showVisual();
    }).catch(() => {
        showError('The visual editor could not load. You can still edit the Markdown directly.');
    });

    mode.addEventListener('click', () => {
        error.hidden = true;
        try {
            if (visual.hidden) {
                showVisual();
                editor.focus();
            } else {
                syncMarkdown();
                visual.hidden = true;
                textarea.hidden = false;
                mode.textContent = 'Visual editor';
                textarea.focus();
            }
        } catch {
            showError('Could not switch editors for these instructions.');
        }
    });

    form.addEventListener('submit', (event) => {
        try {
            syncMarkdown();
        } catch {
            event.preventDefault();
            showError('Could not read the visual editor. Your instructions were not saved.');
        }
    });

    preview.hidden = false;
    preview.addEventListener('click', async () => {
        error.hidden = true;
        preview.disabled = true;
        try {
            const markdown = syncMarkdown();
            const body = new FormData(form);
            const response = await fetch(form.dataset.previewUrl, {
                method: 'POST', body, credentials: 'same-origin',
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok || response.redirected) throw new Error('Preview is unavailable. Check the length and try again.');
            const html = await response.text();
            if (syncMarkdown() !== markdown) return;
            output.innerHTML = html;
            input.hidden = true;
            output.hidden = false;
            preview.hidden = true;
            edit.hidden = false;
            edit.focus();
        } catch (failure) {
            showError(failure.message);
        } finally {
            preview.disabled = false;
        }
    });

    edit.addEventListener('click', () => {
        output.hidden = true;
        input.hidden = false;
        edit.hidden = true;
        preview.hidden = false;
        if (visual.hidden) textarea.focus();
        else editor.focus();
    });
});
