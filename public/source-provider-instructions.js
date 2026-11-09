const sourceProvider = document.querySelector('[data-source-provider]');
if (sourceProvider) {
    const instructions = document.querySelectorAll('[data-provider-instructions]');
    const updateInstructions = () => {
        instructions.forEach((panel) => {
            panel.hidden = panel.dataset.providerInstructions !== sourceProvider.value;
        });
    };
    sourceProvider.addEventListener('change', updateInstructions);
    updateInstructions();
}
