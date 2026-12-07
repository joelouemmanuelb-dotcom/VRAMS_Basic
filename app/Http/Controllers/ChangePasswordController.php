<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class ChangePasswordController extends Controller
{
    public function show(): View
    {
        $verified = session('password_change_verified_role') === session('vrams_access_role')
            && is_numeric(session('password_change_verified_at'))
            && now()->timestamp - (int) session('password_change_verified_at') <= 300;

        if (! $verified) {
            session()->forget([
                'password_change_verified_role',
                'password_change_verified_at',
            ]);
        }

        return view('change-password', [
            'verified' => $verified,
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_code' => ['required', 'string'],
        ]);

        $role = $request->session()->get('vrams_access_role');

        if (! in_array($role, ['admin', 'staff'], true)) {
            abort(403);
        }

        $hash = DB::table('access_credentials')
            ->where('role', $role)
            ->value('password_hash');

        if (! is_string($hash) || ! Hash::check($validated['current_code'], $hash)) {
            $request->session()->forget([
                'password_change_verified_role',
                'password_change_verified_at',
            ]);

            return back()->withErrors([
                'current_code' => 'The current security code is incorrect.',
            ]);
        }

        $request->session()->put([
            'password_change_verified_role' => $role,
            'password_change_verified_at' => now()->timestamp,
        ]);

        return redirect()
            ->route('password.change')
            ->with('success', 'Current security code verified. You may now enter a new code.');
    }

    public function update(Request $request): RedirectResponse
    {
        $role = $request->session()->get('vrams_access_role');

        $verifiedRole = $request->session()->get('password_change_verified_role');
        $verifiedAt = $request->session()->get('password_change_verified_at');

        $verificationValid = in_array($role, ['admin', 'staff'], true)
            && $verifiedRole === $role
            && is_numeric($verifiedAt)
            && now()->timestamp - (int) $verifiedAt <= 300;

        if (! $verificationValid) {
            $request->session()->forget([
                'password_change_verified_role',
                'password_change_verified_at',
            ]);

            return redirect()
                ->route('password.change')
                ->withErrors(['current_code' => 'Please verify your current security code again.']);
        }

        $validated = $request->validate([
            'new_code' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $currentHash = DB::table('access_credentials')
            ->where('role', $role)
            ->value('password_hash');

        if (! is_string($currentHash) || Hash::check($validated['new_code'], $currentHash)) {
            return back()->withErrors([
                'new_code' => 'Your new security code must be different from your current code.',
            ]);
        }

        DB::table('access_credentials')
            ->where('role', $role)
            ->update([
                'password_hash' => Hash::make($validated['new_code']),
                'updated_at' => now(),
            ]);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('access.show')
            ->with('success', 'Your security code has been changed successfully. Please log in using your new code.');
    }
}
