<?php

namespace App\Http\Controllers\Auth;

use App\Accounts\LoginCodeResult;
use App\Accounts\LoginCodes;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\RateLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kyle, 2026-12-14: the emailed-code step after the password, for everyone
 * but the ICT Super Admin (whose authenticator step stays Fortify's). The
 * pending sign-in is the session's login.id, set by AuthenticateOrChallenge.
 */
class EmailCodeController extends Controller
{
    public const SESSION_KEYS = ['login.id', 'login.remember', 'login.method', 'login.code_sent'];

    private const MESSAGES = [
        'wrong' => 'That code is not right. Check the email and try again.',
        'locked' => 'Too many wrong codes. Send a new code to try again.',
        'none' => 'That code has expired. Send a new code.',
    ];

    public function __construct(private readonly LoginCodes $codes) {}

    public function store(Request $request): Response
    {
        $request->validate(['code' => ['required', 'string', 'max:12']], ['code.required' => 'Enter the code from the email.']);

        $user = $this->pendingUser($request);
        if (! $user instanceof User) {
            return $user;
        }

        $result = $this->codes->verify($user, (string) $request->input('code'));
        if ($result !== LoginCodeResult::Valid) {
            return back()->withErrors(['code' => self::MESSAGES[$result->value]]);
        }

        Auth::login($user, false);
        RateLimits::forgiveLoginStep($request, $user);
        $request->session()->forget(self::SESSION_KEYS);
        $request->session()->regenerate();

        return app(TwoFactorLoginResponse::class)->toResponse($request);
    }

    public function resend(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user instanceof User) {
            return $user;
        }

        $wait = $this->codes->resendWait($user);
        if ($wait > 0) {
            return redirect()->route('two-factor.login')->withErrors(['code' => "Wait {$wait} seconds before sending another code."]);
        }

        // Only a sent code starts the wait (final review): after a failure, Send A New Code works at once.
        $sent = $this->codes->issue($user);
        if ($sent) {
            $this->codes->hit($user);
        }
        $request->session()->put('login.code_sent', $sent);

        return $sent
            ? redirect()->route('two-factor.login')->with('status', 'A new code has been sent.')
            : redirect()->route('two-factor.login');
    }

    /** The account waiting on a code, or a redirect back to sign-in (timed out, disabled or locked meanwhile). */
    private function pendingUser(Request $request): User|RedirectResponse
    {
        $id = $request->session()->get('login.id');
        $user = $id === null || $request->session()->get('login.method') !== 'email' ? null : User::query()->find($id);

        if ($user === null) {
            $request->session()->forget(self::SESSION_KEYS);

            return redirect()->route('login')->with('status', 'Your sign-in timed out. Sign in again.');
        }

        if (! $user->isActive() || $user->isLocked() || ($user->isVendor() && ! $user->organisation?->active)) {
            $request->session()->forget(self::SESSION_KEYS);

            return redirect()->route('login')->with('status', 'This account cannot sign in. Contact ICT.');
        }

        return $user;
    }
}
