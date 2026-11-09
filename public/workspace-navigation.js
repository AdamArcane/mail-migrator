(() => {
    const sidebar = document.querySelector('.workspace-sidebar');
    const toggle = document.querySelector('.navigation-toggle');
    if (!sidebar || !toggle) return;
    const mobile = window.matchMedia('(max-width: 900px)');

    function setOpen(open) {
        sidebar.dataset.menuOpen = String(open);
        toggle.setAttribute('aria-expanded', String(open));
        toggle.setAttribute('aria-label', open ? 'Close navigation' : 'Open navigation');
    }

    toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
    sidebar.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && mobile.matches && toggle.getAttribute('aria-expanded') === 'true') {
            setOpen(false);
            toggle.focus();
        }
    });
    mobile.addEventListener('change', () => {
        const focusWasInNavigation = document.activeElement?.closest('#workspace-navigation, #workspace-account');
        setOpen(false);
        if (mobile.matches && focusWasInNavigation) toggle.focus();
    });
    setOpen(false);
})();
