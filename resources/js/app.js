
import { applyBufferedAttendanceChange, processAttendanceChange } from './attendance-sync.js';

const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

const syncIndicator = document.querySelector('[data-attendance-sync]');
const conflictDialog = document.querySelector('[data-attendance-conflict]');
const pendingMembers = new Set();
const bufferedChanges = new Map();
let pendingConflict = null;
let conflictCountdown = null;
let confirmingConflict = false;
let polling = false;
let sessionMismatch = false;
let attendanceCursor = Number(syncIndicator?.dataset.cursor || 0);

function controlsFor(memberId) {
    return document.querySelector(`.attendance-controls[data-member-id="${memberId}"]`);
}

function renderAttendance(controls, status, version) {
    if (!controls) return;

    controls.dataset.version = String(version);
    controls.querySelectorAll('.attendance-button').forEach((button) => {
        const selected = button.dataset.status === status;
        button.classList.toggle('selected', selected);
        button.classList.toggle('present', selected && status === 'present');
        button.classList.toggle('absent', selected && status === 'absent');
        button.setAttribute('aria-pressed', selected ? 'true' : 'false');
    });
}

function setSyncStatus(message) {
    if (syncIndicator) syncIndicator.textContent = message;
}

async function sendAttendance(controls, status, version) {
    const response = await fetch(`/members/${controls.dataset.memberId}/attendance`, {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrfToken,
        },
        body: JSON.stringify({
            attendance_status: status,
            version,
            session_id: Number(conflictDialog?.dataset.sessionId),
        }),
    });
    const body = await response.json();

    if (response.status === 409 && body.session_changed) {
        const error = new Error('Attendance session changed');
        error.sessionChanged = true;
        throw error;
    }
    if (response.status === 409 && body.conflict) return body;
    if (!response.ok) throw new Error('Unable to save attendance.');

    renderAttendance(controls, body.attendance_status, body.version);
    setSyncStatus('Synced just now');
    return null;
}

function releasePendingMember(controls) {
    const memberId = controls.dataset.memberId;
    pendingMembers.delete(memberId);
    applyBufferedAttendanceChange(memberId, controls, bufferedChanges, renderAttendance);
    controls.querySelectorAll('.attendance-button').forEach((button) => {
        button.disabled = sessionMismatch;
    });
}

function stopForSessionChange() {
    sessionMismatch = true;
    pendingMembers.clear();
    bufferedChanges.clear();
    if (pendingConflict) {
        window.clearInterval(conflictCountdown);
        pendingConflict = null;
        if (conflictDialog?.open) conflictDialog.close();
    }
    document.querySelectorAll('.attendance-controls .attendance-button').forEach((button) => {
        button.disabled = true;
    });
    setSyncStatus('Attendance session changed; reload to continue');
}

function closeConflict(keepLatest = true) {
    if (!pendingConflict) return;
    window.clearInterval(conflictCountdown);
    const { controls } = pendingConflict;
    if (keepLatest) {
        renderAttendance(controls, pendingConflict.latestStatus, pendingConflict.latestVersion);
    }
    pendingMembers.delete(controls.dataset.memberId);
    pendingConflict = null;
    if (conflictDialog?.open) conflictDialog.close();
    applyBufferedAttendanceChange(controls.dataset.memberId, controls, bufferedChanges, renderAttendance);
    controls?.querySelectorAll('.attendance-button').forEach((button) => { button.disabled = sessionMismatch; });
}

function showConflict(controls, attemptedStatus, conflict) {
    if (!conflictDialog) return;
    renderAttendance(controls, conflict.attendance_status, conflict.version);
    pendingConflict = {
        controls,
        attemptedStatus,
        latestStatus: conflict.attendance_status,
        latestVersion: conflict.version,
    };
    conflictDialog.querySelector('[data-conflict-member]').textContent = `${controls.dataset.memberKey} — ${controls.dataset.memberName}`;
    conflictDialog.querySelector('[data-conflict-latest]').textContent = conflict.attendance_status || 'Unmarked';
    conflictDialog.querySelector('[data-conflict-attempted]').textContent = attemptedStatus;
    const countdown = conflictDialog.querySelector('[data-conflict-countdown]');
    let remaining = 15;
    countdown.textContent = String(remaining);
    if (!conflictDialog.open) conflictDialog.showModal();
    window.clearInterval(conflictCountdown);
    conflictCountdown = window.setInterval(() => {
        remaining -= 1;
        countdown.textContent = String(remaining);
        if (remaining <= 0) closeConflict();
    }, 1000);
}

document.querySelectorAll('.attendance-controls').forEach((controls) => {
    controls.querySelectorAll('.attendance-button').forEach((button) => {
        button.setAttribute('aria-pressed', button.classList.contains('selected') ? 'true' : 'false');
        button.addEventListener('click', async () => {
            if (pendingMembers.has(controls.dataset.memberId)) return;
            const status = button.dataset.status;
            const version = Number(controls.dataset.version || 0);
            pendingMembers.add(controls.dataset.memberId);
            controls.querySelectorAll('.attendance-button').forEach((item) => { item.disabled = true; });
            setSyncStatus('Syncing...');

            try {
                const conflict = await sendAttendance(controls, status, version);
                if (conflict) {
                    showConflict(controls, status, conflict);
                    return;
                }
                releasePendingMember(controls);
            } catch (error) {
                if (error.sessionChanged) {
                    stopForSessionChange();
                } else {
                    releasePendingMember(controls);
                    setSyncStatus('Connection unavailable');
                }
            }
        });
    });
});

if (conflictDialog) {
    conflictDialog.querySelector('[data-conflict-keep]')?.addEventListener('click', () => closeConflict());
    conflictDialog.querySelector('[data-conflict-confirm]')?.addEventListener('click', async (event) => {
        if (!pendingConflict || event.currentTarget.disabled) return;
        const confirmButton = event.currentTarget;
        confirmingConflict = true;
        confirmButton.disabled = true;
        conflictDialog.querySelector('[data-conflict-keep]').disabled = true;
        window.clearInterval(conflictCountdown);
        const { controls, attemptedStatus, latestVersion } = pendingConflict;
        try {
            const conflict = await sendAttendance(controls, attemptedStatus, latestVersion);
            if (conflict) {
                showConflict(controls, attemptedStatus, conflict);
            } else {
                closeConflict(false);
            }
        } catch (error) {
            if (error.sessionChanged) {
                stopForSessionChange();
            } else {
                setSyncStatus('Connection unavailable');
                closeConflict();
            }
        } finally {
            confirmingConflict = false;
            confirmButton.disabled = false;
            conflictDialog.querySelector('[data-conflict-keep]').disabled = false;
        }
    });
    conflictDialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        if (!confirmingConflict) closeConflict();
    });
}

async function pollAttendance() {
    if (polling || document.hidden || !syncIndicator || sessionMismatch) return;
    polling = true;
    try {
        let hasMore = true;
        while (hasMore && !document.hidden && !sessionMismatch) {
            const response = await fetch(`/attendance/changes?since=${attendanceCursor}`, {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok) throw new Error('Sync unavailable');
            const result = await response.json();
            if (result.session_id !== Number(conflictDialog?.dataset.sessionId)) {
                stopForSessionChange();
                return;
            }

            // Advance only after every returned change has been applied or safely buffered.
            result.changes.forEach((change) => {
                const controls = controlsFor(change.member_id);
                processAttendanceChange(change, controls, pendingMembers, bufferedChanges, renderAttendance);
            });
            attendanceCursor = Number(result.next_cursor);
            syncIndicator.dataset.cursor = String(attendanceCursor);
            hasMore = result.has_more === true;
        }
        if (!sessionMismatch) setSyncStatus('Synced just now');
    } catch (error) {
        setSyncStatus('Connection unavailable');
    } finally {
        polling = false;
    }
}

if (syncIndicator) {
    window.setInterval(pollAttendance, 4000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) pollAttendance();
    });
}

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
