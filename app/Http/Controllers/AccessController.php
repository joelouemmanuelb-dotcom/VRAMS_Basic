<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AccessController extends Controller
{
    public function show(): View|RedirectResponse
    {
        if (in_array(session('vrams_access_role'), ['admin', 'staff', 'guest'], true)) {
            return redirect()->route('dashboard');
        }

        return view('access');
    }

    public function authenticate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'role' => ['required', 'in:admin,staff'],
            'code' => ['required', 'string'],
        ]);

        $hash = DB::table('access_credentials')
            ->where('role', $validated['role'])
            ->value('password_hash');

        if (! is_string($hash) || $hash === '' || ! Hash::check($validated['code'], $hash)) {
            return back()
                ->withErrors(['code' => 'The security code is incorrect. Please try again.'])
                ->withInput(['role' => $validated['role']]);
        }

        $request->session()->regenerate();
        $request->session()->put('vrams_access_role', $validated['role']);

        return redirect()->route('dashboard');
    }

    public function showGuestAgreement(): View|RedirectResponse
    {
        if (in_array(session('vrams_access_role'), ['admin', 'staff', 'guest'], true)) {
            return redirect()->route('dashboard');
        }

        return view('guest-agreement');
    }

    public function guest(Request $request): RedirectResponse
    {
        $request->validate([
            'agreement_accepted' => ['required', 'accepted'],
        ]);

        $request->session()->regenerate();
        $request->session()->put('vrams_access_role', 'guest');

        return redirect()->route('dashboard');
    }

    public function leave(Request $request): RedirectResponse
    {
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('access.show')->with('success', 'You have left the current access mode.');
    }

}
