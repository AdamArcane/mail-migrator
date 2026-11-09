const refreshInterval = 5000;
const requestRows = '#operator-results';

function isUsingResults(results) {
    return results.contains(document.activeElement) || document.getElementById('operator-modal')?.open;
}

async function refreshRequests() {
    try {
        const current = document.querySelector(requestRows);
        if (document.hidden || !current || isUsingResults(current)) {
            return;
        }

        const response = await fetch(location.href, {
            credentials: 'same-origin',
            cache: 'no-store',
            signal: AbortSignal.timeout(refreshInterval),
        });
        if (!response.ok) {
            return;
        }

        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const updated = page.querySelector(requestRows);
        if (updated && !isUsingResults(current) && !current.isEqualNode(updated)) {
            current.replaceWith(updated);
        }
    } catch {
        // Keep the last visible result and retry after a temporary connection failure.
    } finally {
        setTimeout(refreshRequests, refreshInterval);
    }
}

setTimeout(refreshRequests, refreshInterval);
