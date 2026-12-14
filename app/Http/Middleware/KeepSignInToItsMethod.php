<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kyle, 2026-12-14: a sign-in waiting on an emailed code may not finish on
 * Fortify's authenticator form (an old authenticator or recovery code from
 * before the change), and the reverse.
 */
class KeepSignInToItsMethod
{
    public function handle(Request $request, Closure $next): Response
    {
        $method = $request->hasSession() ? $request->session()->get('login.method') : null;

        if ($method === 'email' && $request->routeIs('two-factor.login.store')) {
            return redirect()->route('two-factor.login');
        }

        return $next($request);
    }
}
