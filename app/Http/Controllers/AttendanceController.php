<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function update(Request $request, Member $member)
    {
        $validated = $request->validate([
            'attendance_status' => ['required', 'in:present,absent'],
        ]);

        $session = AttendanceSession::where('is_active', true)->firstOrFail();

        $record = AttendanceRecord::updateOrCreate(
            [
                'attendance_session_id' => $session->id,
                'member_id' => $member->id,
            ],
            [
                'attendance_status' => $validated['attendance_status'],
            ],
        );

        return response()->json([
            'member_id' => $member->member_id,
            'attendance_status' => $record->attendance_status,
        ]);
    }
}
