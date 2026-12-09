document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm]');
    if (form && !window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});

document.querySelectorAll('input[type="date"][name="start_date"]').forEach((startInput) => {
    const endInput = startInput.form?.querySelector('input[type="date"][name="end_date"]');
    if (!endInput) return;

    startInput.addEventListener('change', () => {
        endInput.min = startInput.value;
        if (endInput.value && endInput.value < startInput.value) {
            endInput.value = startInput.value;
        }
    });
});

const draftDialog = document.querySelector('#draft-request-dialog');
if (draftDialog) {
    const requestIdInput = draftDialog.querySelector('#draft-dialog-request-id');
    const dateRange = draftDialog.querySelector('#draft-dialog-range');
    const note = draftDialog.querySelector('#draft-dialog-note');

    document.addEventListener('click', (event) => {
        const draftButton = event.target.closest('[data-draft-request]');
        if (draftButton) {
            requestIdInput.value = draftButton.dataset.requestId;
            dateRange.textContent = draftButton.dataset.range;
            note.textContent = `Poznámka: ${draftButton.dataset.note}`;
            draftDialog.showModal();
            return;
        }

        if (event.target.closest('[data-close-draft-dialog]')) {
            draftDialog.close();
        }
    });
}