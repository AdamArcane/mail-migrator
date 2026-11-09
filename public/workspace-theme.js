(() => {
    const root = document.documentElement;
    const storageKey = 'arcane-workspace-theme';
    const themes = ['light', 'dark', 'system'];
    let preference;

    try {
        preference = localStorage.getItem(storageKey);
    } catch {
        // The theme still works for this page if storage is unavailable.
    }
    root.dataset.theme = themes.includes(preference) ? preference : 'system';

    document.addEventListener('DOMContentLoaded', () => {
        const switcher = document.querySelector('.theme-switcher');
        if (!switcher) return;

        function selectTheme(theme) {
            root.dataset.theme = themes.includes(theme) ? theme : 'system';
            switcher.querySelector(`input[value="${root.dataset.theme}"]`).checked = true;
        }

        selectTheme(root.dataset.theme);
        switcher.hidden = false;
        switcher.addEventListener('change', (event) => {
            selectTheme(event.target.value);
            try {
                localStorage.setItem(storageKey, root.dataset.theme);
            } catch {
                // Keep the selected theme for the current page.
            }
        });
        window.addEventListener('storage', (event) => {
            if (event.key === storageKey || event.key === null) selectTheme(event.newValue);
        });
    });
})();
