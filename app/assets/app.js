const composeDialog = document.querySelector('#compose-dialog');

if (composeDialog instanceof HTMLDialogElement) {
    document.querySelectorAll('[data-open-compose]').forEach((button) => {
        button.addEventListener('click', () => composeDialog.showModal());
    });

    document.querySelectorAll('[data-close-compose]').forEach((button) => {
        button.addEventListener('click', () => composeDialog.close());
    });

    composeDialog.addEventListener('click', (event) => {
        if (event.target === composeDialog) composeDialog.close();
    });

    if (composeDialog.dataset.openOnLoad === 'true') composeDialog.showModal();
}
