const confirmation = document.getElementById('rentalPostConfirmation');

if (confirmation) {
    const title = confirmation.querySelector('h2');
    const postTitle = confirmation.querySelector('[data-confirm-post]');
    const reasonGroup = confirmation.querySelector('[data-confirm-reason]');
    const reason = confirmation.querySelector('textarea');
    const cancel = confirmation.querySelector('[data-confirm-cancel]');
    const confirm = confirmation.querySelector('button[type="submit"]');
    let pendingForm = null;

    document.addEventListener('submit', (event) => {
        const form = event.target.closest('form[data-moderation-action]');
        if (!form) return;

        event.preventDefault();
        pendingForm = form;
        const requiresReason = form.hasAttribute('data-requires-reason');

        title.textContent = form.dataset.moderationAction;
        postTitle.textContent = form.dataset.postTitle;
        reasonGroup.hidden = !requiresReason;
        reason.required = requiresReason;
        reason.value = '';
        reason.setCustomValidity('');
        confirm.classList.toggle('rp-btn-danger-solid', requiresReason);
        confirmation.showModal();
        (requiresReason ? reason : cancel).focus();
    });

    reason.addEventListener('input', () => reason.setCustomValidity(''));
    cancel.addEventListener('click', () => confirmation.close());
    confirmation.addEventListener('close', () => {
        pendingForm = null;
    });

    confirmation.querySelector('form').addEventListener('submit', (event) => {
        event.preventDefault();
        if (!pendingForm) return;

        const form = pendingForm;
        if (reason.required) {
            const value = reason.value.trim();
            if (!value) {
                reason.setCustomValidity('Vui lòng nhập lý do.');
                reason.reportValidity();
                return;
            }
            form.elements.namedItem('reason').value = value;
        }

        confirmation.close();
        form.submit();
    });
}
