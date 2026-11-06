for (const button of document.querySelectorAll('button[data-copy]')) {
    button.addEventListener('click', async () => {
        const field = document.getElementById(button.dataset.copy);
        const status = document.getElementById('copy-status');
        try {
            await navigator.clipboard.writeText(field.value);
            status.textContent = 'Link copied.';
        } catch {
            field.focus();
            field.select();
            status.textContent = 'Link selected. Use your usual copy shortcut.';
        }
    });
}
