(() => {
    const dialog = document.getElementById('operator-modal');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    const title = document.getElementById('operator-modal-title');
    const body = dialog.querySelector('[data-modal-body]');
    let loading = null;

    document.addEventListener('click', async (event) => {
        const close = event.target.closest('[data-modal-close]');
        if (close && dialog.contains(close)) {
            dialog.close();
            return;
        }
        const trigger = event.target.closest('a[data-modal-open]');
        if (!trigger || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        loading?.abort();
        loading = new AbortController();
        title.textContent = trigger.dataset.modalTitle || trigger.getAttribute('aria-label') || trigger.textContent.trim();
        body.textContent = 'Loading…';
        const menu = trigger.closest('.migration-actions-menu');
        if (menu) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
        dialog.showModal();

        const url = new URL(trigger.href);
        url.searchParams.set('modal', '1');
        try {
            const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: loading.signal });
            if (!response.ok || new URL(response.url).pathname !== url.pathname) throw new Error('Modal content unavailable');
            const html = await response.text();
            if (dialog.open) {
                body.innerHTML = html;
                body.querySelector('input:not([type="hidden"])')?.focus();
            }
        } catch (error) {
            if (error.name === 'AbortError' || !dialog.open) return;
            body.replaceChildren();
            const message = document.createElement('p');
            message.textContent = 'Could not load this action here.';
            const fallback = document.createElement('a');
            fallback.href = trigger.href;
            fallback.textContent = 'Open the full page';
            body.append(message, fallback);
        }
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', () => {
        loading?.abort();
        loading = null;
        body.replaceChildren();
    });
})();
