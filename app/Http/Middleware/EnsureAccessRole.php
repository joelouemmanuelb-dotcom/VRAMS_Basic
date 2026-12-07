<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccessRole
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $role = $request->session()->get('vrams_access_role');

        if (! is_string($role) || ! in_array($role, ['admin', 'staff', 'guest'], true)) {
            return redirect()->route('access.show');
        }

        if ($allowedRoles !== [] && ! in_array($role, $allowedRoles, true)) {
            abort(403, 'Your current access mode does not permit this action.');
        }

        $response = $next($request);

        $response->headers->set(
            'Cache-Control',
            'no-store, no-cache, must-revalidate, max-age=0, private'
        );

        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', 'Sat, 01 Jan 2000 00:00:00 GMT');

        return $response;
    }
}
