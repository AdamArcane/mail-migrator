document.addEventListener('click', async (event) => {
    const button = event.target.closest('button[data-copy]');
    if (!button) return;
    const content = button.closest('.operator-links-content');
    const field = document.getElementById(button.dataset.copy);
    const status = content?.querySelector('#copy-status');
    if (!field || !status) return;
    try {
        await navigator.clipboard.writeText(field.value);
        status.textContent = 'Link copied.';
    } catch {
        field.focus();
        field.select();
        status.textContent = 'Link selected. Use your usual copy shortcut.';
    }
});
