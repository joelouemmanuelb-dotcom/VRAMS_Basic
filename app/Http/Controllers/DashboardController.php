<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use App\Services\MemberImportPreviewStore;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class DashboardController extends Controller
{
    public function __construct(private MemberImportPreviewStore $previewStore) {}

    public function index(Request $request)
    {
        $this->previewStore->cleanupExpired();
        $session = AttendanceSession::where('is_active', true)->first();

        $baseQuery = Member::query();
        if ($session) {
            $baseQuery->leftJoin('attendance_records', function ($join) use ($session) {
                $join->on('attendance_records.member_id', '=', 'members.id')
                    ->where('attendance_records.attendance_session_id', '=', $session->id);
            });
        }

        $card = $request->string('card')->toString();
        $cardFilters = [
            'present' => ['attendance_status' => 'present'],
            'absent' => ['attendance_status' => 'absent'],
            'present_migs' => ['status' => 'MIGS', 'attendance_status' => 'present'],
            'absent_migs' => ['status' => 'MIGS', 'attendance_status' => 'absent'],
            'present_non_migs' => ['status' => 'Non-MIGS', 'attendance_status' => 'present'],
            'absent_non_migs' => ['status' => 'Non-MIGS', 'attendance_status' => 'absent'],
        ];

        $membersQuery = clone $baseQuery;
        if ($session) {
            $membersQuery->select(
                'members.*',
                'attendance_records.attendance_status',
            );
        } else {
            $membersQuery->select('members.*');
        }

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $membersQuery->where(function ($query) use ($search) {
                $query->whereRaw('LOWER(members.member_id) LIKE ?', ['%'.strtolower($search).'%'])
                    ->orWhereRaw('LOWER(members.name) LIKE ?', ['%'.strtolower($search).'%']);
            });
        }

        if ($request->filled('status') && in_array($request->string('status')->toString(), ['MIGS', 'Non-MIGS'], true)) {
            $membersQuery->where('members.status', $request->string('status')->toString());
        }

        $attendance = $request->string('attendance')->toString();
        if (in_array($attendance, ['present', 'absent', 'unmarked'], true) && $session) {
            if ($attendance === 'unmarked') {
                $membersQuery->whereNull('attendance_records.attendance_status');
            } else {
                $membersQuery->where('attendance_records.attendance_status', $attendance);
            }
        }

        if (isset($cardFilters[$card]) && $session) {
            $filters = $cardFilters[$card];
            if (isset($filters['status'])) {
                $membersQuery->where('members.status', $filters['status']);
            }
            if (isset($filters['attendance_status'])) {
                $membersQuery->where('attendance_records.attendance_status', $filters['attendance_status']);
            }
        }

        $members = $membersQuery
            ->orderBy('members.record_number')
            ->orderBy('members.id')
            ->paginate(25)
            ->withQueryString();

        $stats = [
            'present' => 0,
            'absent' => 0,
            'present_migs' => 0,
            'absent_migs' => 0,
            'present_non_migs' => 0,
            'absent_non_migs' => 0,
        ];

        if ($session) {
            $attendanceBase = AttendanceRecord::query()
                ->join('members', 'members.id', '=', 'attendance_records.member_id')
                ->where('attendance_records.attendance_session_id', $session->id);

            $stats['present'] = (clone $attendanceBase)->where('attendance_status', 'present')->count();
            $stats['absent'] = (clone $attendanceBase)->where('attendance_status', 'absent')->count();
            $stats['present_migs'] = (clone $attendanceBase)->where('members.status', 'MIGS')->where('attendance_status', 'present')->count();
            $stats['absent_migs'] = (clone $attendanceBase)->where('members.status', 'MIGS')->where('attendance_status', 'absent')->count();
            $stats['present_non_migs'] = (clone $attendanceBase)->where('members.status', 'Non-MIGS')->where('attendance_status', 'present')->count();
            $stats['absent_non_migs'] = (clone $attendanceBase)->where('members.status', 'Non-MIGS')->where('attendance_status', 'absent')->count();
        }

        $importDiscovery = $request->session()->get('member_import_discovery');
        $importPreview = $request->session()->get('member_import_preview');
        $previewRows = null;
        $previewAvailable = true;
        $duplicateReviewCount = 0;
        $duplicateUnresolvedCount = 0;
        $appendAvailable = false;
        $duplicateDecisions = $request->session()->get('member_import_duplicate_decisions', []);
        $duplicateDecisions = is_array($duplicateDecisions) ? $duplicateDecisions : [];

        if (is_array($importPreview)) {
            $perPage = 50;
            $page = max(1, (int) $request->query('preview_page', 1));
            $request->session()->put('member_import_preview_page', $page);
            $previewPage = $this->previewStore->page(
                $importPreview['token'],
                (string) $request->session()->get('member_import_preview_search', ''),
                $page,
                $perPage,
            );
            $previewAvailable = $previewPage['available'];
            $previewRows = new LengthAwarePaginator(
                $previewPage['items'],
                $previewPage['total'],
                $perPage,
                $page,
                [
                    'path' => route('dashboard'),
                    'pageName' => 'preview_page',
                ],
            );
            $previewRows->withQueryString();
            if (($importPreview['mode'] ?? null) === 'append') {
                $duplicateReviewCount = $this->previewStore->duplicateCount($importPreview['token']);
                $appendAvailable = ($importPreview['total_records'] ?? 0) > 0
                    && ($importPreview['errors'] ?? []) === []
                    && ($importPreview['append_validated_completed'] ?? false) !== true
                    && $previewAvailable;
                $resolvedIds = array_filter(
                    $duplicateDecisions,
                    static fn ($decision): bool => in_array($decision, ['incoming', 'existing'], true),
                );
                $duplicateUnresolvedCount = max(0, $duplicateReviewCount - count($resolvedIds));
            }
        }

        return view('dashboard', [
            'members' => $members,
            'stats' => $stats,
            'activeCard' => $card,
            'importDiscovery' => $importDiscovery,
            'importPreview' => $importPreview,
            'previewRows' => $previewRows,
            'previewAvailable' => $previewAvailable,
            'duplicateReviewCount' => $duplicateReviewCount,
            'duplicateUnresolvedCount' => $duplicateUnresolvedCount,
            'appendAvailable' => $appendAvailable,
            'activeSession' => $session,
        ]);
    }
}
