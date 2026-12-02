<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceSessionExport;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use App\Services\MemberImportOperationStore;
use App\Services\MemberRegisterStateStore;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class AttendanceSessionController extends Controller
{
    public function __construct(
        private MemberImportOperationStore $operationStore,
        private MemberRegisterStateStore $registerState,
    ) {}

    public function export()
    {
        $session = AttendanceSession::query()->where('is_active', true)->firstOrFail();
        $sessionDate = $session->started_at?->format('Ymd-His') ?? 'date-not-recorded';
        $filename = 'attendance-'.Str::slug($session->name).'-'.$sessionDate.'.xlsx';

        return Excel::download(
            new AttendanceSessionExport($session),
            $filename,
            \Maatwebsite\Excel\Excel::XLSX,
        );
    }

    public function clear(Request $request)
    {
        $request->validate([
            'confirm_clear' => ['required', 'accepted'],
            'clear_token' => ['required', 'uuid'],
        ]);

        try {
            $cleared = DB::transaction(function () use ($request): bool {
                $registerVersion = $this->registerState->lock();
                if (! $this->operationStore->consumeClearConfirmation(
                    $request->string('clear_token')->toString(),
                    $registerVersion,
                )) {
                    return false;
                }

                AttendanceRecord::query()->delete();
                Member::query()->delete();
                AttendanceSession::query()->delete();

                $this->registerState->incrementLocked();

                return true;
            });
        } catch (QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'confirm_clear' => 'The register could not be cleared. No changes were saved.',
            ]);
        }

        if (! $cleared) {
            throw ValidationException::withMessages([
                'clear_token' => 'This clear confirmation is expired, already used, or no longer applies. Reload the dashboard and confirm again.',
            ]);
        }

        return redirect()->route('dashboard')->with(
            'success',
            'The attendance sessions and member register were cleared.',
        );
    }
}
