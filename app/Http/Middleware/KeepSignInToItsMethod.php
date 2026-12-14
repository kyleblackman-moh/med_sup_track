<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kyle, 2026-12-14: a sign-in waiting on an emailed code may not finish on
 * Fortify's authenticator form (an old authenticator code from before the
 * change), and nobody signs in with a recovery code.
 */
class KeepSignInToItsMethod
{
    public function handle(Request $request, Closure $next): Response
    {
        $method = $request->hasSession() ? $request->session()->get('login.method') : null;

        if ($method === 'email' && $request->routeIs('two-factor.login.store')) {
            return redirect()->route('two-factor.login');
        }

        // Kyle, 2026-12-14: recovery codes are not used by anyone, so one saved
        // before the change cannot finish a sign-in.
        if ($request->routeIs('two-factor.login.store') && $request->filled('recovery_code')) {
            return redirect()->route('two-factor.login')->withErrors(['code' => 'Recovery codes are no longer used. Enter the code from your authenticator app, or ask another ICT Super Admin to reset your MFA.']);
        }

        return $next($request);
    }
}
