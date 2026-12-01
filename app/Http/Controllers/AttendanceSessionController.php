<?php

namespace App\Http\Controllers;

use App\Exports\AttendanceSessionExport;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class AttendanceSessionController extends Controller
{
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
        ]);

        try {
            DB::transaction(function () {
                AttendanceRecord::query()->delete();
                Member::query()->delete();
                AttendanceSession::query()->delete();
            });
        } catch (QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'confirm_clear' => 'The register could not be cleared. No changes were saved.',
            ]);
        }

        return redirect()->route('dashboard')->with(
            'success',
            'The attendance sessions and member register were cleared.',
        );
    }
}
