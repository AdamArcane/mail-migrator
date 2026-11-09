(() => {
    const picker = document.querySelector('[data-folder-picker]');
    if (!picker) return;
    const folders = () => [...picker.querySelectorAll('input[name="folders[]"]')];
    const rowCheckbox = (node) => node.querySelector(':scope > .folder-row input[type="checkbox"]');
    const root = picker.querySelector('[data-destination-root]');
    const overridePayload = picker.querySelector('[data-folder-overrides]');
    const headingCount = picker.querySelector('[data-folder-heading-count]');
    const rootStatus = picker.querySelector('[data-destination-root-status]');
    const search = picker.querySelector('[data-folder-search]');
    const clearSearch = picker.querySelector('[data-folder-search-clear]');
    const searchResults = picker.querySelector('[data-folder-search-results]');
    const form = picker.closest('form');
    const conflictNotice = form.querySelector('[data-folder-conflict-notice]');
    let firstConflict = null;
    const nodes = [...picker.querySelectorAll('[data-folder-node]')].reverse();
    const toggles = [...picker.querySelectorAll('.folder-toggle')];
    let savedExpansion = null;
    let openEditor = null;

    function setBranchExpanded(toggle, expanded) {
        document.getElementById(toggle.getAttribute('aria-controls')).hidden = !expanded;
        toggle.setAttribute('aria-expanded', String(expanded));
        toggle.setAttribute('aria-label', `${expanded ? 'Collapse' : 'Expand'} ${toggle.dataset.folderLabel} subfolders`);
        toggle.querySelector('span').textContent = expanded ? '▾' : '▸';
    }

    function filterFolders() {
        const query = search.value.trim().toLowerCase();
        clearSearch.hidden = query === '';
        searchResults.hidden = query === '';
        if (!query) {
            for (const node of nodes) node.hidden = false;
            savedExpansion?.forEach((expanded, toggle) => setBranchExpanded(toggle, expanded));
            savedExpansion = null;
            searchResults.textContent = '';
            return;
        }
        savedExpansion ??= new Map(toggles.map((toggle) => [toggle, toggle.getAttribute('aria-expanded') === 'true']));
        const parents = new Set();
        let matches = 0;
        for (const node of nodes) {
            const match = node.dataset.folderPath.toLowerCase().includes(query);
            node.hidden = !match && !parents.has(node);
            if (node.hidden) continue;
            if (match && rowCheckbox(node).name === 'folders[]') matches++;
            parents.add(node.parentElement.closest('[data-folder-node]'));
            const toggle = node.querySelector(':scope > .folder-row > .folder-toggle');
            if (toggle) setBranchExpanded(toggle, parents.has(node));
        }
        searchResults.textContent = matches
            ? `${matches} matching ${matches === 1 ? 'folder' : 'folders'}. Bulk selection applies to all folders.`
            : 'No folders match your search.';
    }

    function setEditor(editor, open, moveFocus = false) {
        const trigger = editor.parentElement.querySelector(':scope > .folder-row [data-folder-map-toggle]');
        if (open && openEditor && openEditor !== editor) setEditor(openEditor, false);
        editor.hidden = !open;
        trigger.setAttribute('aria-expanded', String(open));
        openEditor = open ? editor : (openEditor === editor ? null : openEditor);
        if (moveFocus) (open ? editor.querySelector('[data-folder-override]') : trigger).focus();
    }

    function updateDestinations() {
        const overrides = [];
        const proposedTargets = new Map();
        const conflicts = new Set();
        const destinationRoot = root.value.trim();
        if (rootStatus) rootStatus.textContent = destinationRoot || 'Optional';
        for (const editor of picker.querySelectorAll('[data-folder-destination]')) {
            const node = editor.parentElement;
            const row = node.querySelector(':scope > .folder-row');
            const checkbox = rowCheckbox(node);
            const input = editor.querySelector('[data-folder-override]');
            const trigger = row.querySelector('[data-folder-map-toggle]');
            const route = row.querySelector('[data-folder-route]');
            const warning = node.querySelector(':scope > [data-folder-mapping-warning]');
            const exact = input.value !== '' && input.value === input.dataset.exactTarget;
            const path = exact ? input.value : input.value.trim();
            trigger.hidden = !checkbox.checked;
            trigger.disabled = !checkbox.checked;
            input.disabled = !checkbox.checked;
            warning.hidden = true;
            warning.textContent = '';
            if (!checkbox.checked) {
                route.hidden = true;
                if (openEditor === editor) setEditor(editor, false);
                continue;
            }
            const proposed = path || editor.dataset.defaultPath;
            const target = !exact && destinationRoot ? `${destinationRoot}/${proposed}` : proposed;
            const display = exact ? input.dataset.exactDisplay : target;
            route.querySelector('[data-folder-target]').textContent = display;
            route.hidden = display === editor.dataset.defaultPath;
            warning.textContent = exact && destinationRoot ? 'Edit this saved path to make it relative to the root.' : '';
            const key = target.normalize('NFC').toLowerCase();
            if (proposedTargets.has(key)) {
                const duplicate = 'Another selected folder has the same proposed destination.';
                warning.textContent ||= duplicate;
                const other = proposedTargets.get(key);
                other.textContent ||= duplicate;
                other.hidden = false;
                conflicts.add(other);
                conflicts.add(warning);
            } else {
                proposedTargets.set(key, warning);
            }
            warning.hidden = warning.textContent === '';
            if (path) overrides.push({ source: checkbox.value, path, exact });
        }
        overridePayload.value = JSON.stringify(overrides);
        firstConflict = conflicts.values().next().value ?? null;
        if (conflictNotice) {
            conflictNotice.hidden = !firstConflict;
            const message = conflictNotice.querySelector('[data-folder-conflict-count]');
            const text = firstConflict ? `${conflicts.size} selected folders have conflicting proposed destinations.` : '';
            if (message.textContent !== text) message.textContent = text;
        }
    }

    function updateSelection() {
        for (const node of nodes) {
            const checkbox = rowCheckbox(node);
            const members = [...node.querySelectorAll('input[name="folders[]"]')];
            const selected = members.filter((input) => input.checked).length;
            if (checkbox.hasAttribute('data-folder-group')) checkbox.checked = members.length > 0 && selected === members.length;
            checkbox.indeterminate = selected > 0 && selected < members.length;
        }
        const inputs = folders();
        const count = inputs.filter((input) => input.checked).length;
        picker.querySelector('[data-folder-count]').textContent = `${count} of ${inputs.length} folders selected`;
        if (headingCount) headingCount.textContent = `${count} ${count === 1 ? 'folder' : 'folders'} to migrate`;
        updateDestinations();
    }

    picker.addEventListener('change', (event) => {
        const checkbox = event.target;
        if (!checkbox.matches('input[type="checkbox"]')) return;
        for (const input of checkbox.closest('[data-folder-node]').querySelectorAll('input[type="checkbox"]')) {
            input.checked = checkbox.checked;
        }
        updateSelection();
    });
    picker.addEventListener('input', (event) => {
        if (event.target.matches('[data-destination-root], [data-folder-override]')) updateDestinations();
    });
    picker.addEventListener('keydown', (event) => {
        if (event.target === search && !event.isComposing && ['Enter', 'Escape'].includes(event.key)) {
            event.preventDefault();
            if (event.key === 'Escape') clearSearch.click();
            return;
        }
        if (!openEditor?.contains(event.target) || !['Escape', 'Enter'].includes(event.key)
            || (event.key === 'Enter' && !event.target.matches('[data-folder-override]'))) return;
        event.preventDefault();
        setEditor(openEditor, false, true);
    });
    conflictNotice?.querySelector('[data-review-folder-conflict]').addEventListener('click', () => {
        if (!firstConflict) return;
        if (search) {
            search.value = '';
            filterFolders();
        }
        picker.open = true;
        const node = firstConflict.closest('[data-folder-node]');
        let parent = node.parentElement.closest('[data-folder-node]');
        while (parent) {
            setBranchExpanded(parent.querySelector(':scope > .folder-row > .folder-toggle'), true);
            parent = parent.parentElement.closest('[data-folder-node]');
        }
        node.querySelector(':scope > .folder-row [data-folder-map-toggle]').focus();
    });
    form.addEventListener('submit', updateDestinations);
    form.addEventListener('invalid', (event) => {
        const panel = event.target.closest('.migration-panel-section');
        if (panel) panel.open = true;
    }, true);
    picker.addEventListener('click', (event) => {
        const mapping = event.target.closest('[data-folder-map-toggle]');
        if (mapping) {
            const editor = document.getElementById(mapping.getAttribute('aria-controls'));
            setEditor(editor, editor.hidden, true);
            return;
        }
        const editorAction = event.target.closest('[data-folder-map-done], [data-folder-map-reset]');
        if (editorAction) {
            const editor = editorAction.closest('[data-folder-destination]');
            if (editorAction.hasAttribute('data-folder-map-reset')) {
                const input = editor.querySelector('[data-folder-override]');
                input.value = '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();
            } else {
                setEditor(editor, false, true);
            }
            return;
        }
        const toggle = event.target.closest('.folder-toggle');
        if (toggle) {
            setBranchExpanded(toggle, toggle.getAttribute('aria-expanded') !== 'true');
            return;
        }
        const action = event.target.closest('[data-folder-action]')?.dataset.folderAction;
        if (!action) return;
        for (const input of folders()) input.checked = action === 'invert' ? !input.checked : action === 'all';
        updateSelection();
        // Notify the surrounding form/polling code that its scope has changed.
        picker.dispatchEvent(new Event('change', { bubbles: true }));
    });
    for (const toggle of toggles) setBranchExpanded(toggle, false);
    if (search) {
        picker.querySelector('[data-folder-search-controls]').hidden = false;
        search.addEventListener('input', filterFolders);
        clearSearch.addEventListener('click', () => {
            search.value = '';
            filterFolders();
            search.focus();
        });
        filterFolders();
    }
    updateSelection();
})();
