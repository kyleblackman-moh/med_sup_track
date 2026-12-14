<?php

namespace App\Http\Controllers\Security;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\MfaSecurityNotice;
use App\Support\Audit;
use App\Support\LandingPage;
use App\Support\MfaEnforcement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;

/**
 * MFA-1: enrolment (authenticator QR, secret key, 6-digit confirm) and
 * Security settings. Kyle, 2026-12-14: no recovery codes for anyone; a Super
 * Admin who loses their phone is reset by another Super Admin (MfaReset).
 *
 * There is no "disable": users cannot turn MFA off. Fortify's own two-factor
 * management endpoints are refused in routes/web.php; only an administrator
 * can reset a user's MFA (App\Accounts\MfaReset).
 */
class MfaController extends Controller
{
    /** Examples named on the setup page. */
    public const APP_EXAMPLES = ['Google Authenticator', 'Microsoft Authenticator'];

    public function setup(Request $request, EnableTwoFactorAuthentication $enable): Response|RedirectResponse
    {
        $user = $request->user();

        // Kyle, 2026-12-14: only authenticator users (the ICT Super Admin) set up an app.
        if (MfaEnforcement::enrolled($user) || ! MfaEnforcement::usesAuthenticator($user)) {
            return redirect()->route('security.edit');
        }

        // The secret is created once and kept until confirmed, so a reload shows the same QR.
        if (blank($user->two_factor_secret)) {
            $enable($user);
            $user->refresh();
        }

        return Inertia::render('security/mfa-setup', [
            'qr_svg' => $user->twoFactorQrCodeSvg(),
            'secret' => Fortify::currentEncrypter()->decrypt($user->two_factor_secret),
            'apps' => self::APP_EXAMPLES,
        ]);
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        $validated = $request->validate(
            ['code' => ['required', 'string', 'regex:/^\d{6}$/']],
            ['code.required' => 'Enter the 6-digit code from your authenticator app.', 'code.regex' => 'Enter the 6-digit code from your authenticator app.'],
        );

        $user = $request->user();
        if (MfaEnforcement::enrolled($user)) {
            return redirect()->route('security.edit');
        }

        try {
            DB::transaction(function () use ($confirm, $user, $validated) {
                $confirm($user, $validated['code']);
                // Kyle, 2026-12-14: no recovery codes. Fortify makes a set when the app is
                // paired; keep an empty list instead, so none exist to be used.
                $user->forceFill(['two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt('[]')])->save();

                Audit::record(AuditAction::MfaEnrolled, ['type' => 'user', 'id' => $user->id], null, ['user_id' => $user->id], $user);
            });
        } catch (ValidationException) {
            throw ValidationException::withMessages(['code' => 'That code did not match. Check the time on your phone and try the newest code.']);
        }

        // A new session id once the second factor is in place.
        $request->session()->regenerate();

        $user->notify(new MfaSecurityNotice($user->id, MfaSecurityNotice::ENROLLED));

        return redirect(LandingPage::for($user))->with('success', 'Your authenticator app is set up.');
    }

    /** Security settings: how this account signs in, and when the app was set up. */
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/security', [
            'mfa' => [
                // Kyle, 2026-12-14: 'email' (a code emailed at each sign-in) or 'authenticator' (the ICT Super Admin).
                'method' => MfaEnforcement::usesAuthenticator($user) ? 'authenticator' : 'email',
                'enrolled' => MfaEnforcement::enrolled($user),
                'confirmed_at' => $user->two_factor_confirmed_at?->copy()->utc()->toIso8601ZuluString(),
            ],
        ]);
    }
}
