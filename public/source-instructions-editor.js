document.querySelectorAll('[data-markdown-editor]').forEach((form) => {
    const textarea = form.querySelector('textarea[name="instructions"]');
    const input = form.querySelector('[data-markdown-input]');
    const output = form.querySelector('[data-markdown-output]');
    const error = form.querySelector('[data-markdown-error]');
    const preview = form.querySelector('[data-markdown-preview]');
    const edit = form.querySelector('[data-markdown-edit]');

    const insert = (before, after, placeholder) => {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const selected = textarea.value.slice(start, end) || placeholder;
        textarea.setRangeText(before + selected + after, start, end, 'select');
        textarea.focus();
        textarea.setSelectionRange(start + before.length, start + before.length + selected.length);
    };

    form.querySelectorAll('[data-markdown-format]').forEach((button) => {
        button.addEventListener('click', () => {
            const action = button.dataset.markdownFormat;
            if (action === 'bold') insert('**', '**', 'bold text');
            if (action === 'link') insert('[', '](https://example.com)', 'link text');
            if (action === 'list') insert('- ', '', 'list item');
        });
    });

    preview.addEventListener('click', async () => {
        error.hidden = true;
        try {
            const body = new FormData();
            body.set('_token', form.querySelector('input[name="_token"]').value);
            body.set('instructions', textarea.value);
            const response = await fetch(form.dataset.previewUrl, {
                method: 'POST', body, credentials: 'same-origin',
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok || response.redirected) throw new Error('Preview is unavailable. Check the length and try again.');
            output.innerHTML = await response.text();
            input.hidden = true;
            output.hidden = false;
            preview.hidden = true;
            edit.hidden = false;
        } catch (failure) {
            error.textContent = failure.message;
            error.hidden = false;
        }
    });

    edit.addEventListener('click', () => {
        output.hidden = true;
        input.hidden = false;
        edit.hidden = true;
        preview.hidden = false;
        textarea.focus();
    });
});
