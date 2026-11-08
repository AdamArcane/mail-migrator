(() => {
    const picker = document.querySelector('[data-folder-picker]');
    if (!picker) return;
    const folders = () => [...picker.querySelectorAll('input[name="folders[]"]')];
    const rowCheckbox = (node) => node.querySelector(':scope > .folder-row input[type="checkbox"]');

    function updateSelection() {
        for (const node of [...picker.querySelectorAll('[data-folder-node]')].reverse()) {
            const checkbox = rowCheckbox(node);
            const members = [...node.querySelectorAll('input[name="folders[]"]')];
            const selected = members.filter((input) => input.checked).length;
            if (checkbox.hasAttribute('data-folder-group')) checkbox.checked = members.length > 0 && selected === members.length;
            checkbox.indeterminate = selected > 0 && selected < members.length;
        }
        const inputs = folders();
        picker.querySelector('[data-folder-count]').textContent = `${inputs.filter((input) => input.checked).length} of ${inputs.length} folders selected`;
    }

    picker.addEventListener('change', (event) => {
        const checkbox = event.target;
        if (!checkbox.matches('input[type="checkbox"]')) return;
        for (const input of checkbox.closest('[data-folder-node]').querySelectorAll('input[type="checkbox"]')) {
            input.checked = checkbox.checked;
        }
        updateSelection();
    });
    picker.addEventListener('click', (event) => {
        const toggle = event.target.closest('.folder-toggle');
        if (toggle) {
            const expanded = toggle.getAttribute('aria-expanded') !== 'true';
            document.getElementById(toggle.getAttribute('aria-controls')).hidden = !expanded;
            toggle.setAttribute('aria-expanded', String(expanded));
            toggle.setAttribute('aria-label', `${expanded ? 'Collapse' : 'Expand'} ${toggle.dataset.folderLabel} subfolders`);
            toggle.querySelector('span').textContent = expanded ? '▾' : '▸';
            return;
        }
        const action = event.target.closest('[data-folder-action]')?.dataset.folderAction;
        if (!action) return;
        for (const input of folders()) input.checked = action === 'invert' ? !input.checked : action === 'all';
        updateSelection();
        // Notify the surrounding form/polling code that its scope has changed.
        picker.dispatchEvent(new Event('change', { bubbles: true }));
    });
    for (const toggle of picker.querySelectorAll('.folder-toggle')) {
        document.getElementById(toggle.getAttribute('aria-controls')).hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', `Expand ${toggle.dataset.folderLabel} subfolders`);
        toggle.querySelector('span').textContent = '▸';
    }
    updateSelection();
})();
