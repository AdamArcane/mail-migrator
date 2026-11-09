(() => {
    async function refreshProgress() {
        const current = document.querySelector('#migration-progress');
        if (!current || current.dataset.poll !== 'true') return;
        try {
            if (!document.hidden) {
                const response = await fetch(location.href, {
                    credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(5000),
                });
                if (response.ok) {
                    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const updated = page.querySelector('#migration-progress');
                    if (!updated) return;
                    // Keep the fetched progress panel inside its card for the card update below.
                    if (!current.isEqualNode(updated)) current.replaceWith(updated.cloneNode(true));
                    for (const selector of ['[data-migration-feedback]', '[data-migration-status]', '[data-migration-detail]', '[data-migration-actions]', '[data-migration-stages]', '[data-attempt-history]' ]) {
                        const previous = document.querySelector(selector);
                        const next = page.querySelector(selector);
                        if (previous && next && (previous.contains(document.activeElement)
                            || (previous.dataset.state === next.dataset.state
                                && (previous.querySelector('details[open]') || previous.querySelector('form[data-edited]'))))) continue;
                        if (previous && next && !previous.isEqualNode(next)) previous.replaceWith(next);
                        else if (previous && !next) previous.remove();
                    }
                }
            }
        } catch {
            // Preserve the last known count and retry after a temporary outage.
        } finally {
            setTimeout(refreshProgress, 5000);
        }
    }
    document.addEventListener('input', (event) => {
        const form = event.target.closest('form');
        if (form) form.dataset.edited = 'true';
    });
    document.addEventListener('change', (event) => {
        const form = event.target.closest('form');
        if (form) form.dataset.edited = 'true';
    });
    setTimeout(refreshProgress, 5000);
})();
