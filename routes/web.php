<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceSessionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MemberImportController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ChangePasswordController;

Route::get('/access', [AccessController::class, 'show'])->name('access.show');
Route::post('/access/authenticate', [AccessController::class, 'authenticate'])->name('access.authenticate');
Route::get('/access/guest-agreement', [AccessController::class, 'showGuestAgreement'])
    ->name('access.guest-agreement');
Route::post('/access/guest', [AccessController::class, 'guest'])->name('access.guest');
Route::post('/access/leave', [AccessController::class, 'leave'])->name('access.leave');


Route::middleware('access:admin,staff,guest')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::view('/about', 'about')->name('about');
});

Route::middleware('access:admin,staff')->group(function () {
    Route::get('/attendance/changes', [AttendanceController::class, 'changes'])->name('attendance.changes');
    Route::patch('/members/{member}/attendance', [AttendanceController::class, 'update'])->name('attendance.update');

    // Change Password
    Route::get('/change-password', [ChangePasswordController::class, 'show'])->name('password.change');
    Route::post('/change-password/verify', [ChangePasswordController::class, 'verify'])->name('password.verify');
    Route::post('/change-password/update', [ChangePasswordController::class, 'update'])->name('password.update');
});

Route::middleware('access:admin')->group(function () {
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
});
