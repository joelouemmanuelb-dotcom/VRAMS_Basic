<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use App\Services\MemberRegisterStateStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    public function __construct(private MemberRegisterStateStore $registerState) {}

    public function update(Request $request, Member $member)
    {
        $validated = $request->validate([
            'attendance_status' => ['required', 'in:present,absent'],
        ]);

        $record = DB::transaction(function () use ($member, $validated): AttendanceRecord {
            $this->registerState->lock();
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
            $this->registerState->incrementLocked();

            return $record;
        });

        return response()->json([
            'member_id' => $member->member_id,
            'attendance_status' => $record->attendance_status,
        ]);
    }
}
