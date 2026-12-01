<?php

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceSessionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MemberImportController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

Route::middleware('throttle:60,1')->group(function () {
    Route::get('/attendance/export', [AttendanceSessionController::class, 'export'])->name('attendance.export');
    Route::post('/attendance/clear', [AttendanceSessionController::class, 'clear'])->name('attendance.clear');
    Route::post('/imports/inspect', [MemberImportController::class, 'inspect'])->name('imports.inspect');
    Route::post('/imports/worksheets/select', [MemberImportController::class, 'selectWorksheet'])->name('imports.worksheets.select');
    Route::post('/imports/preview/search', [MemberImportController::class, 'searchPreview'])->name('imports.preview.search');
    Route::post('/imports/append', [MemberImportController::class, 'confirmAppend'])->name('imports.append');
    Route::post('/imports/append-all', [MemberImportController::class, 'confirmAppendAll'])->name('imports.append_all');
    Route::get('/imports/duplicates', [MemberImportController::class, 'duplicateReview'])->name('imports.duplicates');
    Route::post('/imports/duplicates/resolve', [MemberImportController::class, 'resolveDuplicate'])->name('imports.duplicates.resolve');
    Route::post('/imports/replacement/confirm', [MemberImportController::class, 'confirmReplacement'])->name('imports.replacement.confirm');
    Route::post('/imports/cancel', [MemberImportController::class, 'cancel'])->name('imports.cancel');
    Route::patch('/members/{member}/attendance', [AttendanceController::class, 'update'])->name('attendance.update');
});
