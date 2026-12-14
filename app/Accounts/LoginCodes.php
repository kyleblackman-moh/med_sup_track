<?php

namespace App\Accounts;

use App\Enums\AuditAction;
use App\Models\LoginCode as LoginCodeRow;
use App\Models\User;
use App\Notifications\LoginCode;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Kyle, 2026-12-14: emailed sign-in codes for everyone but the ICT Super Admin.
 * A code is 6 digits, kept only as sha256, works once, expires after
 * mfa.email_code_minutes and ends after MAX_ATTEMPTS wrong tries. A new code
 * ends every earlier one. The code itself is never audited or logged.
 */
final class LoginCodes
{
    public const MAX_ATTEMPTS = 5;

    /** One send a minute, five in fifteen minutes, per account. */
    private const PER_MINUTE = 1;

    private const PER_WINDOW = 5;

    private const WINDOW_SECONDS = 900;

    public static function minutes(): int
    {
        return max(1, (int) config('mfa.email_code_minutes', 10));
    }

    /** Create a code and email it. False when the mail could not be sent (no usable code then). */
    public function issue(User $user): bool
    {
        $this->endOpenCodes($user);

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $row = LoginCodeRow::query()->create([
            'user_id' => $user->id,
            'code_hash' => hash('sha256', $code),
            'expires_at' => Carbon::now()->addMinutes(self::minutes()),
        ]);

        try {
            $user->notify(new LoginCode($code, $row->expires_at));
        } catch (Throwable $e) {
            $row->forceFill(['used_at' => Carbon::now()])->save();
            Log::error('Sign-in code email failed', ['user_id' => $user->id, 'exception' => $e::class]);
            Audit::recordBestEffort(AuditAction::MailSendFailed, self::subject($user), [
                'notification' => 'login_code',
                'exception' => $e::class,
            ], Audit::ACTOR_SYSTEM);

            return false;
        }

        Audit::recordBestEffort(AuditAction::MfaCodeSent, self::subject($user), ['minutes' => self::minutes()], $user);

        return true;
    }

    /** Check what the person typed against their newest open code. */
    public function verify(User $user, string $input): LoginCodeResult
    {
        $typed = preg_replace('/[\s-]+/', '', $input) ?? '';
        $row = LoginCodeRow::query()
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', Carbon::now())
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return LoginCodeResult::None;
        }

        if ($typed !== '' && hash_equals($row->code_hash, hash('sha256', $typed))) {
            $row->forceFill(['used_at' => Carbon::now()])->save();
            Audit::recordBestEffort(AuditAction::MfaCodeVerified, self::subject($user), ['attempts' => $row->attempts], $user);

            return LoginCodeResult::Valid;
        }

        $attempts = $row->attempts + 1;
        $locked = $attempts >= self::MAX_ATTEMPTS;
        $row->forceFill(['attempts' => $attempts, 'used_at' => $locked ? Carbon::now() : null])->save();
        Audit::recordBestEffort(
            $locked ? AuditAction::MfaCodeLocked : AuditAction::MfaCodeFailed,
            self::subject($user),
            ['attempts' => $attempts],
            $user,
        );

        return $locked ? LoginCodeResult::Locked : LoginCodeResult::Wrong;
    }

    /** Seconds until another code may be sent (0: now). */
    public function resendWait(User $user): int
    {
        $wait = 0;
        if (RateLimiter::tooManyAttempts(self::minuteKey($user), self::PER_MINUTE)) {
            $wait = RateLimiter::availableIn(self::minuteKey($user));
        }
        if (RateLimiter::tooManyAttempts(self::windowKey($user), self::PER_WINDOW)) {
            $wait = max($wait, RateLimiter::availableIn(self::windowKey($user)));
        }

        return $wait;
    }

    /** Count one send against both limits. */
    public function hit(User $user): void
    {
        RateLimiter::hit(self::minuteKey($user), 60);
        RateLimiter::hit(self::windowKey($user), self::WINDOW_SECONDS);
    }

    /** "k•••@health.gov.tt": enough to recognise the mailbox, not to read the address. */
    public function maskedEmail(User $user): string
    {
        [$local, $domain] = array_pad(explode('@', (string) $user->email, 2), 2, '');

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }

    private function endOpenCodes(User $user): void
    {
        LoginCodeRow::query()->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => Carbon::now()]);
    }

    /** @return array{type: string, id: int} */
    private static function subject(User $user): array
    {
        return ['type' => 'user', 'id' => $user->id];
    }

    private static function minuteKey(User $user): string
    {
        return "login-code:{$user->id}:minute";
    }

    private static function windowKey(User $user): string
    {
        return "login-code:{$user->id}:window";
    }
}
