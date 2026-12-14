<?php

namespace App\Support;

use App\Enums\Permission;
use App\Models\User;
use RuntimeException;

/**
 * MFA-1: whether multi-factor sign-in is enforced, and which factor each user uses.
 *
 * mfa.enforce may be false only in the local environment. assertAllowed runs
 * at boot (AppServiceProvider), so a production or staging deploy with the
 * flag off fails to start instead of running without MFA.
 */
final class MfaEnforcement
{
    public static function enforced(): bool
    {
        return (bool) config('mfa.enforce');
    }

    /** @throws RuntimeException when enforcement is off outside local */
    public static function assertAllowed(string $environment, bool $enforce): void
    {
        if (! $enforce && $environment !== 'local') {
            throw new RuntimeException("mfa.enforce may be false only when APP_ENV=local (APP_ENV is {$environment}).");
        }
    }

    /** A confirmed authenticator: a secret and a confirmation time. */
    public static function enrolled(User $user): bool
    {
        return filled($user->two_factor_secret) && $user->two_factor_confirmed_at !== null;
    }

    /** Kyle, 2026-12-14: signs in with an authenticator app (mfa.authenticator, the ICT Super Admin only). */
    public static function usesAuthenticator(User $user): bool
    {
        return $user->can(Permission::MfaAuthenticator->value);
    }

    /** Whether this user must set up an authenticator before using the app. */
    public static function required(User $user): bool
    {
        return self::enforced() && self::usesAuthenticator($user);
    }

    /**
     * Kyle, 2026-12-14: which code sign-in asks for after the password.
     * 'authenticator' for an app user with a confirmed app, 'email' for
     * everyone else while enforced, null when no code is asked (enforcement
     * off locally). An app user without a confirmed app (newly made Super
     * Admin, or after Reset MFA) gets an emailed code first, then setup:
     * never the password alone (final review, 2026-12-14).
     */
    public static function challengeMethod(User $user): ?string
    {
        if (self::usesAuthenticator($user) && self::enrolled($user)) {
            return 'authenticator';
        }

        return self::enforced() ? 'email' : null;
    }
}
