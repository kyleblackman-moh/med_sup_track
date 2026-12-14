<?php

namespace App\Http\Controllers\Auth;

use App\Accounts\AccountActivations;
use App\Http\Controllers\Controller;
use App\Support\MfaEnforcement;
use App\Support\PasswordPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * IT-ADMIN (spec 8.2): the emailed activation link. GET checks the signature
 * (signed middleware: tampered or past expires_at is 403), then that the link
 * is still open; POST sets the password once (AccountActivations::accept).
 * The person then signs in: an ICT Super Admin pairs an authenticator app
 * (EnsureMfaEnrolled); everyone else gets an emailed code at each sign-in.
 *
 * Passwords: the app policy (Password::defaults(): 12+ characters, mixed case,
 * a number) plus, behind admin.passwords.check_breached (default on), a
 * breached-password check.
 */
class ActivationController extends Controller
{
    public const INVALID = 'This activation link has expired or has already been used. Ask your administrator to send a new one.';

    public function show(Request $request, string $invitation, AccountActivations $activations): Response
    {
        $open = $activations->find($invitation, (string) $request->query('token'));

        return Inertia::render('auth/activate', [
            'valid' => $open !== null,
            'invitation' => $open?->id,
            'token' => $open !== null ? (string) $request->query('token') : null,
            'email' => $open?->user?->email,
            'message' => $open === null ? self::INVALID : null,
            'password_rules' => PasswordPolicy::checklist(),
            // Kyle, 2026-12-14: only an authenticator-app account (ICT Super Admin) sees the
            // Set Password, Pair Authenticator strip; everyone else signs in with an emailed code.
            'uses_authenticator' => $open?->user !== null && MfaEnforcement::usesAuthenticator($open->user),
        ]);
    }

    public function store(Request $request, string $invitation, AccountActivations $activations): RedirectResponse
    {
        $request->validate([
            'token' => ['required', 'string', 'max:'.AccountActivations::TOKEN_LENGTH],
            'password' => ['required', 'confirmed', self::passwordRule()],
        ]);

        $user = $activations->accept($invitation, (string) $request->input('token'), (string) $request->input('password'));
        if ($user === null) {
            throw ValidationException::withMessages(['token' => self::INVALID]);
        }

        // Kyle, 2026-12-14: the ICT Super Admin sets up an app; everyone else gets an emailed code.
        return to_route('login')->with('status', MfaEnforcement::usesAuthenticator($user)
            ? 'Your account is active. Sign in to set up your authenticator app.'
            : 'Your account is active. Sign in, and we will email you a code to finish.');
    }

    public static function passwordRule(): Password
    {
        $rule = Password::default();

        return config('admin.passwords.check_breached', true) ? $rule->uncompromised() : $rule;
    }
}
