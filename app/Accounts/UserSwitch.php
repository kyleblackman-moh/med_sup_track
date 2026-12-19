<?php

namespace App\Accounts;

use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Kyle, 2026-12-13: the ICT Super Admin "must have the ability to do
 * everything all the roles can do". They act as another user: the session
 * signs in as that user (so every permission, case, assignment and
 * organisation check is exactly theirs) and remembers who switched in, for
 * the way back and for the audit log (Audit::record adds switched_by_user_id).
 *
 * The session is swapped directly, not through Auth::login, so the user's
 * sign-in history (Login event, last sign-in) is untouched. The person who
 * switched has already passed their own password and MFA.
 *
 * Never: yourself, another holder of users.switch or users.grant_admin, an
 * account that is not active, or a switch inside a switch.
 */
final class UserSwitch
{
    /** Session key: the id of the user who switched in. */
    public const SESSION = 'switched_by_user_id';

    public static function active(Request $request): bool
    {
        return $request->hasSession() && $request->session()->has(self::SESSION);
    }

    /** The user who switched in, while a switch is active. */
    public static function by(Request $request): ?User
    {
        $id = self::active($request) ? $request->session()->get(self::SESSION) : null;

        return $id === null ? null : User::query()->find($id);
    }

    /**
     * Kyle, 2026-12-16: "Kyle Blackman - CMO": the name of the person who switched in, then the
     * role of the account they act as (every role, for staff with several). Display only.
     */
    public static function label(User $by, User $user): string
    {
        $roles = $user->roles->map(fn ($r) => Role::tryFrom($r->name)?->label())->filter()->sort()->implode(', ');

        return $roles === '' ? $by->name : "{$by->name} - {$roles}";
    }

    /** The message shown after a switch. */
    public static function startedMessage(User $by, User $user): string
    {
        return 'You are now '.self::label($by, $user).", acting as {$user->name}. Everything you do is recorded as done by you on their behalf.";
    }

    /** May $actor act as $user? (No reasons; UserPolicy::switchTo and start() use it.) */
    public static function allows(User $actor, User $user): bool
    {
        return $actor->can(Permission::AdminAccess->value)
            && $actor->can(Permission::UsersSwitch->value)
            && ! $actor->is($user)
            && $user->isActive()
            && ! $user->can(Permission::UsersSwitch->value)
            && ! $user->can(Permission::UsersGrantAdmin->value);
    }

    /** @throws ValidationException when the switch is not allowed now */
    public static function start(Request $request, User $actor, User $user): void
    {
        if (self::active($request)) {
            throw ValidationException::withMessages(['switch' => 'Go back to your own account before acting as another user.']);
        }
        if (! self::allows($actor, $user)) {
            throw ValidationException::withMessages(['switch' => 'You cannot act as this user. Only an active account without Super Admin access can be used.']);
        }

        Audit::record(AuditAction::UserSwitchStarted, ['type' => 'user', 'id' => $user->id], null, [
            'user_id' => $user->id,
        ], $actor);

        self::signInAs($request, $user);
        $request->session()->put(self::SESSION, $actor->id);
    }

    /**
     * Back to the account that switched in. If that account can no longer
     * sign in (disabled meanwhile), the session ends instead.
     *
     * @return User|null the account now signed in, or null when signed out
     */
    public static function leave(Request $request): ?User
    {
        $actingAs = $request->user();
        $actor = self::by($request);
        $request->session()->forget(self::SESSION);

        if ($actor === null || ! $actor->isActive() || ! $actor->can(Permission::UsersSwitch->value)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return null;
        }

        Audit::record(AuditAction::UserSwitchEnded, $actingAs === null ? null : ['type' => 'user', 'id' => $actingAs->id], null, [
            'user_id' => $actingAs?->id,
        ], $actor);

        self::signInAs($request, $actor);

        return $actor;
    }

    private static function signInAs(Request $request, User $user): void
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $request->session()->migrate(true);
        $request->session()->put($guard->getName(), $user->getAuthIdentifier());
        $guard->setUser($user);
        $request->setUserResolver(fn () => $user);
    }
}
