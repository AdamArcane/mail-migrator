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
                    if (updated && !current.isEqualNode(updated)) current.replaceWith(updated);
                    for (const selector of ['[data-migration-feedback]', '[data-migration-status]', '[data-migration-detail]', '[data-migration-actions]']) {
                        const previous = document.querySelector(selector);
                        const next = page.querySelector(selector);
                        if (previous && next && previous.dataset.state === next.dataset.state
                            && (previous.contains(document.activeElement) || previous.querySelector('details[open]'))) continue;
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
    setTimeout(refreshProgress, 5000);
})();
