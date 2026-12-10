<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use App\Services\MemberRegisterStateStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    public function __construct(private MemberRegisterStateStore $registerState) {}

    public function update(Request $request, Member $member): JsonResponse
    {
        $validated = $request->validate([
            'attendance_status' => ['required', 'in:present,absent'],
            'version' => ['required', 'integer', 'min:0'],
            'session_id' => ['required', 'integer', 'min:1'],
        ]);

        $result = DB::transaction(function () use ($member, $validated): array {
            $this->registerState->lock();
            $session = AttendanceSession::where('is_active', true)->first();
            if (! $session || $session->id !== (int) $validated['session_id']) {
                return ['session_changed' => true, 'session_id' => $session?->id];
            }
            $record = AttendanceRecord::query()
                ->where('attendance_session_id', $session->id)
                ->where('member_id', $member->id)
                ->lockForUpdate()
                ->first();
            $currentVersion = (int) ($record?->version ?? 0);
            $currentStatus = $record?->attendance_status;

            if ($currentStatus === $validated['attendance_status']) {
                return ['conflict' => false, 'session_changed' => false, 'version' => $currentVersion, 'status' => $currentStatus];
            }

            if ($currentVersion !== (int) $validated['version']) {
                return ['conflict' => true, 'session_changed' => false, 'version' => $currentVersion, 'status' => $currentStatus];
            }

            $nextVersion = $currentVersion + 1;
            $record = AttendanceRecord::updateOrCreate(
                [
                    'attendance_session_id' => $session->id,
                    'member_id' => $member->id,
                ],
                [
                    'attendance_status' => $validated['attendance_status'],
                    'version' => $nextVersion,
                ],
            );
            $this->registerState->incrementLocked();
            DB::table('attendance_changes')->insert([
                'attendance_session_id' => $session->id,
                'member_id' => $member->id,
                'attendance_status' => $record->attendance_status,
                'attendance_record_version' => $nextVersion,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['conflict' => false, 'session_changed' => false, 'version' => $nextVersion, 'status' => $record->attendance_status];
        });

        if ($result['session_changed']) {
            return response()->json([
                'session_changed' => true,
                'session_id' => $result['session_id'],
            ], 409);
        }

        if ($result['conflict']) {
            return response()->json([
                'conflict' => true,
                'member' => ['id' => $member->member_id, 'name' => $member->name],
                'attendance_status' => $result['status'],
                'version' => $result['version'],
            ], 409);
        }

        return response()->json([
            'member_id' => $member->member_id,
            'attendance_status' => $result['status'],
            'version' => $result['version'],
        ]);
    }

    public function changes(Request $request): JsonResponse
    {
        $validated = $request->validate(['since' => ['required', 'integer', 'min:0']]);
        $session = AttendanceSession::where('is_active', true)->first();
        $highWatermark = (int) (DB::table('attendance_changes')->max('id') ?? 0);
        $cursor = min((int) $validated['since'], $highWatermark);

        if (! $session) {
            return response()->json([
                'session_id' => null,
                'high_watermark' => $highWatermark,
                'next_cursor' => $highWatermark,
                'has_more' => false,
                'changes' => [],
            ]);
        }

        $batch = DB::table('attendance_changes')
            ->where('attendance_session_id', $session->id)
            ->where('id', '>', $cursor)
            ->where('id', '<=', $highWatermark)
            ->orderBy('id')
            ->limit(501)
            ->get(['id', 'member_id', 'attendance_status', 'attendance_record_version']);
        $hasMore = $batch->count() > 500;
        $changes = $batch->take(500)->map(fn (object $change): array => [
            'id' => (int) $change->id,
            'member_id' => (int) $change->member_id,
            'attendance_status' => $change->attendance_status,
            'version' => (int) $change->attendance_record_version,
        ])->values();
        $nextCursor = $hasMore ? (int) $changes->last()['id'] : $highWatermark;

        return response()->json([
            'session_id' => $session->id,
            'high_watermark' => $highWatermark,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
            'changes' => $changes,
        ]);
    }
}
