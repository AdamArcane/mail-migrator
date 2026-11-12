(() => {
    const root = document.documentElement;
    if (!root.hasAttribute('data-theme-fallback')) return;

    // Keep the previous browser preference until an operator saves their own.
    let preference;
    try {
        preference = localStorage.getItem('arcane-workspace-theme');
    } catch {
        return;
    }
    if (!['light', 'dark', 'system'].includes(preference)) return;

    root.dataset.theme = preference;
    document.addEventListener('DOMContentLoaded', () => {
        const theme = document.querySelector('select[data-theme-fallback]');
        if (theme) theme.value = preference;
    });
})();
