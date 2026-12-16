<?php

namespace App\Http\Controllers\Admin;

use App\Accounts\UserSwitch;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LandingPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Kyle, 2026-12-13: the ICT Super Admin acts as another user (Admin > Users >
 * the user > Act As This User) and comes back with Return To Super Admin.
 */
class UserSwitchController extends Controller
{
    public function store(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('switchTo', $user);

        UserSwitch::start($request, $request->user(), $user);

        return redirect(LandingPage::for($user))->with('success', 'You are acting as '.UserSwitch::label($user).'. Everything you do is recorded as done by you on their behalf.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        abort_unless(UserSwitch::active($request), 404);

        $actingAs = $request->user();
        $back = UserSwitch::leave($request);

        if ($back === null) {
            return to_route('login')->with('info', 'Your own account can no longer sign in, so you were signed out.');
        }

        return ($actingAs !== null && $back->can('view', $actingAs)
            ? to_route('admin.users.show', $actingAs)
            : redirect(LandingPage::for($back)))->with('success', 'You are back in your own account.');
    }
}
