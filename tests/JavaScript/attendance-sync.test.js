import test from 'node:test';
import assert from 'node:assert/strict';
import { applyBufferedAttendanceChange, processAttendanceChange } from '../../resources/js/attendance-sync.js';

function controls(version = 0) {
    return { dataset: { version: String(version) }, status: null };
}

function render(target, status, version) {
    target.status = status;
    target.dataset.version = String(version);
}

test('multiple changes for one member apply in version order', () => {
    const target = controls();
    const pending = new Set();
    const buffered = new Map();

    processAttendanceChange({ member_id: 7, version: 1, attendance_status: 'present' }, target, pending, buffered, render);
    processAttendanceChange({ member_id: 7, version: 2, attendance_status: 'absent' }, target, pending, buffered, render);

    assert.equal(target.status, 'absent');
    assert.equal(target.dataset.version, '2');
});

test('pending member changes are buffered and the newest version is applied on release', () => {
    const target = controls(2);
    const pending = new Set(['7']);
    const buffered = new Map();

    processAttendanceChange({ member_id: 7, version: 3, attendance_status: 'present' }, target, pending, buffered, render);
    processAttendanceChange({ member_id: 7, version: 4, attendance_status: 'absent' }, target, pending, buffered, render);
    assert.equal(target.status, null);

    pending.delete('7');
    assert.equal(applyBufferedAttendanceChange(7, target, buffered, render), true);
    assert.equal(target.status, 'absent');
    assert.equal(target.dataset.version, '4');
    assert.equal(buffered.has('7'), false);
});

test('buffered event older than a completed request is discarded', () => {
    const target = controls(5);
    const buffered = new Map([['7', { member_id: 7, version: 4, attendance_status: 'absent' }]]);

    assert.equal(applyBufferedAttendanceChange(7, target, buffered, render), false);
    assert.equal(target.dataset.version, '5');
    assert.equal(buffered.has('7'), false);
});
