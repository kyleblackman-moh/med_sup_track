<?php

namespace App\Http\Middleware;

use App\Accounts\UserSwitch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kyle, 2026-12-13: while the ICT Super Admin acts as another user, that
 * user's own sign-in settings (profile, password, MFA) stay theirs. Those
 * routes say so instead of running.
 */
class BlockAccountChangesWhileSwitched
{
    public const BLOCKED = ['profile.update', 'profile.destroy', 'password.update', 'security.mfa.*', 'two-factor.*'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! UserSwitch::active($request) || ! $request->routeIs(...self::BLOCKED)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Go back to your own account to change sign-in settings.'], 403);
        }

        return back()->with('error', 'You are acting as another user. Their profile, password and MFA can only be changed by them.');
    }
}
