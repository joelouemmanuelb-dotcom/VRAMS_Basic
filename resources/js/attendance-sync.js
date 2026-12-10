export function processAttendanceChange(change, controls, pendingMembers, bufferedChanges, render) {
    const memberId = String(change.member_id);

    if (pendingMembers.has(memberId)) {
        const buffered = bufferedChanges.get(memberId);
        if (!buffered || change.version > buffered.version) {
            bufferedChanges.set(memberId, change);
        }
        return;
    }

    if (controls && change.version > Number(controls.dataset.version || 0)) {
        render(controls, change.attendance_status, change.version);
    }
}

export function applyBufferedAttendanceChange(memberId, controls, bufferedChanges, render) {
    const key = String(memberId);
    const change = bufferedChanges.get(key);
    bufferedChanges.delete(key);

    if (!change || !controls || change.version <= Number(controls.dataset.version || 0)) {
        return false;
    }

    render(controls, change.attendance_status, change.version);
    return true;
}
