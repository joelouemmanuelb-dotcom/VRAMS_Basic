
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

document.querySelectorAll('.attendance-controls').forEach((controls) => {
    controls.querySelectorAll('.attendance-button').forEach((button) => {
        button.addEventListener('click', async () => {
            const memberId = controls.dataset.memberId;
            const status = button.dataset.status;

            button.disabled = true;

            try {
                const response = await fetch(`/members/${memberId}/attendance`, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({ attendance_status: status }),
                });

                if (!response.ok) {
                    throw new Error('Unable to save attendance.');
                }

                window.location.reload();
            } catch (error) {
                alert(error.message);
                button.disabled = false;
            }
        });
    });
});

const appendValidatedForm = document.querySelector('#append-validated-form');
const appendConfirmation = document.querySelector('#append-validated-confirmation');

if (appendValidatedForm instanceof HTMLFormElement && appendConfirmation instanceof HTMLDialogElement) {
    const cancelButton = appendConfirmation.querySelector('[data-cancel-append]');
    const confirmButton = appendConfirmation.querySelector('[data-confirm-append]');

    appendValidatedForm.addEventListener('submit', (event) => {
        if (appendValidatedForm.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }

        if (appendValidatedForm.dataset.confirmed !== 'true') {
            event.preventDefault();
            if (!appendConfirmation.open) {
                appendConfirmation.showModal();
            }
            return;
        }

        appendValidatedForm.dataset.submitting = 'true';
        appendValidatedForm.querySelectorAll('button').forEach((button) => {
            button.disabled = true;
        });
    });

    cancelButton?.addEventListener('click', () => {
        appendConfirmation.close();
        appendValidatedForm.dataset.confirmed = 'false';
    });

    confirmButton?.addEventListener('click', () => {
        if (appendValidatedForm.dataset.submitting === 'true') {
            return;
        }

        appendValidatedForm.dataset.confirmed = 'true';
        appendConfirmation.close();
        appendValidatedForm.requestSubmit();
    });
}

document.querySelectorAll('form[data-inspect-form]').forEach((form) => {
    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    form.addEventListener('submit', (event) => {
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }

        form.dataset.submitting = 'true';

        const button = form.querySelector('[data-inspect-submit]');
        const status = form.querySelector('[data-inspect-status]');

        if (status instanceof HTMLElement) {
            status.hidden = false;
        }

        if (button instanceof HTMLButtonElement) {
            button.textContent = 'Inspecting workbook...';
            button.setAttribute('aria-busy', 'true');
            button.style.cursor = 'wait';

            window.setTimeout(() => {
                button.disabled = true;
                button.style.opacity = '0.65';
            }, 0);
        }
    });
});

const clearSessionForm = document.querySelector('#clear-session-form');
const clearConfirmation = document.querySelector('#clear-session-confirmation');

if (clearSessionForm instanceof HTMLFormElement && clearConfirmation instanceof HTMLDialogElement) {
    const confirmationInput = clearSessionForm.querySelector('input[name="confirm_clear"]');
    const cancelButton = clearConfirmation.querySelector('[data-cancel-clear]');
    const confirmButton = clearConfirmation.querySelector('[data-confirm-clear]');

    clearSessionForm.addEventListener('submit', (event) => {
        if (clearSessionForm.dataset.confirmed !== 'true') {
            event.preventDefault();
            if (!clearConfirmation.open) {
                clearConfirmation.showModal();
            }
            return;
        }

        if (clearSessionForm.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }

        clearSessionForm.dataset.submitting = 'true';
        clearSessionForm.querySelectorAll('button').forEach((button) => {
            button.disabled = true;
        });
    });

    cancelButton?.addEventListener('click', () => {
        clearConfirmation.close();
        clearSessionForm.dataset.confirmed = 'false';

        if (confirmationInput instanceof HTMLInputElement) {
            confirmationInput.value = '0';
        }
    });

    confirmButton?.addEventListener('click', () => {
        if (clearSessionForm.dataset.submitting === 'true') {
            return;
        }

        clearSessionForm.dataset.confirmed = 'true';

        if (confirmationInput instanceof HTMLInputElement) {
            confirmationInput.value = '1';
        }

        clearConfirmation.close();
        clearSessionForm.requestSubmit();
    });
}

// Theme preference
const themeStorageKey = 'vrams-basic-theme';

function applyTheme(theme) {
    const selectedTheme = theme === 'dark' ? 'dark' : 'light';

    document.documentElement.dataset.theme = selectedTheme;

    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        button.textContent = selectedTheme === 'dark'
            ? '☀️ Light mode'
            : '🌙 Dark mode';

        button.setAttribute(
            'aria-label',
            selectedTheme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'
        );
    });
}

let savedTheme = 'light';

try {
    savedTheme = localStorage.getItem(themeStorageKey) || 'light';
} catch (error) {
    // Keep light mode if browser storage is unavailable.
}

applyTheme(savedTheme);

document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const nextTheme = document.documentElement.dataset.theme === 'dark'
            ? 'light'
            : 'dark';

        applyTheme(nextTheme);

        try {
            localStorage.setItem(themeStorageKey, nextTheme);
        } catch (error) {
            // Theme still changes for the current page.
        }
    });
});
