<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidMemberImportPreview;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use App\Services\MemberImportOperationStore;
use App\Services\MemberImportPreviewStore;
use App\Services\MemberSearch;
use App\Services\MemberRegisterStateStore;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __construct(
        private MemberImportPreviewStore $previewStore,
        private MemberImportOperationStore $operationStore,
        private MemberRegisterStateStore $registerState,
        private MemberSearch $memberSearch,
    ) {}

    public function index(Request $request)
    {
        $role = $request->session()->get('vrams_access_role');
        $isAdmin = $role === 'admin';
        $canManageAttendance = in_array($role, ['admin', 'staff'], true);
        $attendanceSyncCursor = $canManageAttendance
            ? (int) (DB::table('attendance_changes')->max('id') ?? 0)
            : null;

        if ($isAdmin) {
            $this->previewStore->cleanupExpired();
            $clearConfirmationToken = $this->operationStore->issueClearConfirmation(
                $this->registerState->currentVersion(),
            );
        } else {
            $clearConfirmationToken = null;
        }

        $session = AttendanceSession::where('is_active', true)->first();

        $baseQuery = Member::query();
        if ($session && $canManageAttendance) {
            $baseQuery->leftJoin('attendance_records', function ($join) use ($session) {
                $join->on('attendance_records.member_id', '=', 'members.id')
                    ->where('attendance_records.attendance_session_id', '=', $session->id);
            });
        }

        $card = $canManageAttendance ? $request->string('card')->toString() : '';
        $cardFilters = [
            'present' => ['attendance_status' => 'present'],
            'absent' => ['attendance_status' => 'absent'],
            'present_migs' => ['status' => 'MIGS', 'attendance_status' => 'present'],
            'absent_migs' => ['status' => 'MIGS', 'attendance_status' => 'absent'],
            'present_non_migs' => ['status' => 'Non-MIGS', 'attendance_status' => 'present'],
            'absent_non_migs' => ['status' => 'Non-MIGS', 'attendance_status' => 'absent'],
        ];

        $membersQuery = clone $baseQuery;
        if ($session && $canManageAttendance) {
            $membersQuery->select(
                'members.*',
                'attendance_records.attendance_status',
                'attendance_records.version as attendance_version',
            );
        } else {
            $membersQuery->select('members.*');
        }

        if ($request->filled('status') && in_array($request->string('status')->toString(), ['MIGS', 'Non-MIGS'], true)) {
            $membersQuery->where('members.status', $request->string('status')->toString());
        }

        $attendance = $request->string('attendance')->toString();
        if (in_array($attendance, ['present', 'absent', 'unmarked'], true) && $session && $canManageAttendance) {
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

        $search = trim($request->string('search')->toString());
        if ($search !== '') {
            $matchingIds = $this->memberSearch->matchingIds(clone $membersQuery, $search);
            if ($matchingIds === []) {
                $membersQuery->whereRaw('1 = 0');
            } else {
                $membersQuery->whereIntegerInRaw('members.id', $matchingIds);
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

        if ($session && $canManageAttendance) {
            $attendanceStats = AttendanceRecord::query()
                ->join('members', 'members.id', '=', 'attendance_records.member_id')
                ->where('attendance_records.attendance_session_id', $session->id)
                ->selectRaw(
                    'COUNT(CASE WHEN attendance_records.attendance_status = ? THEN 1 END) AS present,
                    COUNT(CASE WHEN attendance_records.attendance_status = ? THEN 1 END) AS absent,
                    COUNT(CASE WHEN members.status = ? AND attendance_records.attendance_status = ? THEN 1 END) AS present_migs,
                    COUNT(CASE WHEN members.status = ? AND attendance_records.attendance_status = ? THEN 1 END) AS absent_migs,
                    COUNT(CASE WHEN members.status = ? AND attendance_records.attendance_status = ? THEN 1 END) AS present_non_migs,
                    COUNT(CASE WHEN members.status = ? AND attendance_records.attendance_status = ? THEN 1 END) AS absent_non_migs',
                    [
                        'present',
                        'absent',
                        'MIGS',
                        'present',
                        'MIGS',
                        'absent',
                        'Non-MIGS',
                        'present',
                        'Non-MIGS',
                        'absent',
                    ],
                )
                ->first();

            $stats = [
                'present' => (int) $attendanceStats->present,
                'absent' => (int) $attendanceStats->absent,
                'present_migs' => (int) $attendanceStats->present_migs,
                'absent_migs' => (int) $attendanceStats->absent_migs,
                'present_non_migs' => (int) $attendanceStats->present_non_migs,
                'absent_non_migs' => (int) $attendanceStats->absent_non_migs,
            ];
        }

        $importDiscovery = null;
        $importPreview = null;
        $previewRows = null;
        $previewAvailable = false;
        $importPreviewExpired = false;
        $duplicateReviewCount = 0;
        $duplicateUnresolvedCount = 0;
        $appendAvailable = false;

        if ($isAdmin) {
            $importDiscovery = $request->session()->get('member_import_discovery');
            $importPreview = $request->session()->get('member_import_preview');
            $previewRows = null;
            $previewAvailable = true;
            $importPreviewExpired = false;
            $duplicateReviewCount = 0;
            $duplicateUnresolvedCount = 0;
            $appendAvailable = false;
            $duplicateDecisions = $request->session()->get('member_import_duplicate_decisions', []);
            $duplicateDecisions = is_array($duplicateDecisions) ? $duplicateDecisions : [];

            if (is_array($importDiscovery)) {
                $uploadToken = $importDiscovery['upload_token'] ?? null;
                $discoveryValid = in_array($importDiscovery['mode'] ?? null, ['append', 'replace'], true)
                    && is_array($importDiscovery['candidates'] ?? null)
                    && array_is_list($importDiscovery['candidates'])
                    && is_array($importDiscovery['worksheets'] ?? null)
                    && array_is_list($importDiscovery['worksheets']);

                if ($discoveryValid && count($importDiscovery['candidates']) > 1) {
                    try {
                        if (! is_string($uploadToken) || ! is_string($importDiscovery['upload_hash'] ?? null)) {
                            throw new InvalidMemberImportPreview('The worksheet-selection metadata is incomplete.');
                        }
                        $this->previewStore->validateStagedWorkbook($uploadToken, $importDiscovery['upload_hash']);
                    } catch (InvalidMemberImportPreview) {
                        $discoveryValid = false;
                    }
                } elseif ($discoveryValid && $uploadToken !== null) {
                    $discoveryValid = false;
                }

                if (! $discoveryValid) {
                    if (is_string($uploadToken)) {
                        $this->previewStore->deleteStagedWorkbook($uploadToken);
                    }
                    $request->session()->forget('member_import_discovery');
                    $importDiscovery = null;
                    $importPreviewExpired = true;
                }
            }

            if (is_array($importPreview)) {
                try {
                    $this->previewStore->validatePreview($importPreview);
                } catch (InvalidMemberImportPreview) {
                    $this->clearMissingPreview($request, $importPreview['token'] ?? null);
                    $importPreview = null;
                    $previewAvailable = false;
                    $importPreviewExpired = true;
                }
            }

            if (is_array($importPreview)) {
                try {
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
                    if ($previewAvailable) {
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
                    }
                    if ($importPreview['mode'] === 'append' && $previewAvailable) {
                        $duplicateReviewCount = $this->previewStore->duplicateCount($importPreview['token']);
                        $persistedDecisions = $this->operationStore->duplicateDecisions($importPreview['token']);
                        $duplicateDecisions = array_merge($duplicateDecisions, $persistedDecisions);
                        $request->session()->put('member_import_duplicate_decisions', $duplicateDecisions);
                        $appendAvailable = $importPreview['total_records'] > 0
                            && $importPreview['errors'] === []
                            && ($importPreview['append_validated_completed'] ?? false) !== true
                            && $previewAvailable;
                        $resolvedIds = array_filter(
                            $duplicateDecisions,
                            static fn ($decision): bool => in_array($decision, ['incoming', 'existing'], true),
                        );
                        $duplicateUnresolvedCount = max(0, $duplicateReviewCount - count($resolvedIds));
                    }
                } catch (InvalidMemberImportPreview) {
                    $this->clearMissingPreview($request, $importPreview['token']);
                    $importPreview = null;
                    $previewRows = null;
                    $previewAvailable = false;
                    $duplicateReviewCount = 0;
                    $duplicateUnresolvedCount = 0;
                    $appendAvailable = false;
                    $importPreviewExpired = true;
                }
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
            'importPreviewExpired' => $importPreviewExpired,
            'clearConfirmationToken' => $clearConfirmationToken,
            'accessRole' => $role,
            'isAdmin' => $isAdmin,
            'canManageAttendance' => $canManageAttendance,
            'attendanceSyncCursor' => $attendanceSyncCursor,
        ]);
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function clearMissingPreview(Request $request, mixed $token): void
    {
        if (is_string($token)) {
            $this->previewStore->delete($token);
        }
        $request->session()->forget([
            'member_import_preview',
            'member_import_preview_search',
            'member_import_preview_page',
            'member_import_duplicate_decisions',
            'member_import_duplicate_index',
        ]);
    }
}
