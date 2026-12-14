<?php

use App\Accounts\LoginCodeResult;
use App\Accounts\LoginCodes;
use App\Enums\Role;
use App\Models\LoginCode as LoginCodeRow;
use App\Models\User;
use App\Notifications\LoginCode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

// Kyle, 2026-12-14: emailed sign-in codes for everyone but the ICT Super Admin.

uses(DatabaseTransactions::class);

beforeEach(function () {
    config(['mfa.email_code_minutes' => 10]);
});

/** The code in the newest LoginCode email to this user. */
function lastLoginCode(User $user): string
{
    $code = null;
    Notification::assertSentTo($user, LoginCode::class, function (LoginCode $n) use (&$code) {
        $code = $n->code;

        return true;
    });

    return (string) $code;
}

/** A 6-digit string that is not $code. */
function otherCode(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

it('issues a 6-digit code, stores only its hash and emails it', function () {
    Notification::fake();
    $user = caseUser(Role::Cmo);

    expect(app(LoginCodes::class)->issue($user))->toBeTrue();

    $code = lastLoginCode($user);
    $row = LoginCodeRow::query()->where('user_id', $user->id)->sole();

    expect($code)->toMatch('/^\d{6}$/')
        ->and(strlen($row->code_hash))->toBe(64)
        ->and($row->code_hash)->toBe(hash('sha256', $code))
        ->and($row->used_at)->toBeNull();
});

it('accepts a code once only', function () {
    Notification::fake();
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);
    $codes->issue($user);
    $code = lastLoginCode($user);

    expect($codes->verify($user, $code))->toBe(LoginCodeResult::Valid)
        ->and($codes->verify($user, $code))->toBe(LoginCodeResult::None);
});

it('accepts a code with spaces or a dash', function (string $format) {
    Notification::fake();
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);
    $codes->issue($user);
    $code = lastLoginCode($user);

    $typed = sprintf($format, substr($code, 0, 3), substr($code, 3));

    expect($codes->verify($user, $typed))->toBe(LoginCodeResult::Valid);
})->with(['space' => ['%s %s'], 'dash' => ['%s-%s'], 'padded' => [' %s%s ']]);

it('expires a code after the configured minutes', function () {
    Notification::fake();
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);
    $codes->issue($user);
    $code = lastLoginCode($user);

    $this->travel(11)->minutes();

    expect($codes->verify($user, $code))->toBe(LoginCodeResult::None);
});

it('ends a code after 5 wrong attempts', function () {
    Notification::fake();
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);
    $codes->issue($user);
    $code = lastLoginCode($user);

    foreach (range(1, 4) as $i) {
        expect($codes->verify($user, otherCode($code)))->toBe(LoginCodeResult::Wrong);
    }

    expect($codes->verify($user, otherCode($code)))->toBe(LoginCodeResult::Locked)
        ->and($codes->verify($user, $code))->toBe(LoginCodeResult::None);
});

it('cancels older codes when a new one is issued', function () {
    Notification::fake();
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);

    $codes->issue($user);
    $first = lastLoginCode($user);
    Notification::fake();
    $codes->issue($user);
    $second = lastLoginCode($user);

    // A rare equal pair would make the first look valid; the second is what counts.
    if ($first !== $second) {
        expect($codes->verify($user, $first))->toBe(LoginCodeResult::Wrong);
    }
    expect($codes->verify($user, $second))->toBe(LoginCodeResult::Valid);
});

it('never writes the code to the audit log', function () {
    Notification::fake();
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);
    $codes->issue($user);
    $code = lastLoginCode($user);
    $codes->verify($user, otherCode($code));
    $codes->verify($user, $code);

    $metadata = DB::table('audit_logs')->where('subject_type', 'user')->where('subject_id', (string) $user->id)->pluck('metadata')->implode(' ');

    expect(DB::table('audit_logs')->where('subject_id', (string) $user->id)->whereIn('action', ['mfa.code_sent', 'mfa.code_failed', 'mfa.code_verified'])->count())->toBe(3)
        ->and($metadata)->not->toContain($code);
});

it('limits resends to one a minute and five in fifteen minutes', function () {
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);
    RateLimiter::clear("login-code:{$user->id}:minute");
    RateLimiter::clear("login-code:{$user->id}:window");

    expect($codes->resendWait($user))->toBe(0);
    $codes->hit($user);
    expect($codes->resendWait($user))->toBeGreaterThan(0);

    foreach (range(2, 5) as $i) {
        $this->travel(61)->seconds();
        expect($codes->resendWait($user))->toBe(0);
        $codes->hit($user);
    }

    $this->travel(61)->seconds();
    expect($codes->resendWait($user))->toBeGreaterThan(0);
});

it('reports a mail failure and leaves no usable code', function () {
    Notification::shouldReceive('send')->andThrow(new RuntimeException('mail server down'));
    $user = caseUser(Role::Cmo);
    $codes = app(LoginCodes::class);

    expect($codes->issue($user))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'mail.send_failed')->where('subject_id', (string) $user->id)->exists())->toBeTrue()
        ->and(LoginCodeRow::query()->where('user_id', $user->id)->whereNull('used_at')->exists())->toBeFalse();
});

it('masks the email', function () {
    $user = caseUser(Role::Cmo, ['email' => 'kyle-test-'.Str::lower(Str::random(6)).'@health.gov.tt']);

    expect(app(LoginCodes::class)->maskedEmail($user))->toBe('k•••@health.gov.tt');
});
