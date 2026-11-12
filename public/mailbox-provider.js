const mailboxForm = document.querySelector('[data-mailbox-provider-form]');
if (mailboxForm) {
    const provider = mailboxForm.elements.provider;
    const imapFields = mailboxForm.querySelector('[data-imap-fields]');
    const genericFields = mailboxForm.querySelector('[data-generic-imap]');
    const reconnect = mailboxForm.querySelector('[data-oauth-reconnect]');

    const updateFields = () => {
        const generic = provider.value === 'imap';
        const imap = generic || provider.value.startsWith('imap-');
        imapFields.hidden = imapFields.disabled = !imap;
        genericFields.hidden = genericFields.disabled = !generic;
        reconnect.hidden = imap || provider.value !== mailboxForm.dataset.currentProvider;
        mailboxForm.elements.reconnect.disabled = reconnect.hidden;
    };
    provider.addEventListener('change', updateFields);
    updateFields();
}
