<?php

use App\Enums\Role;
use App\Models\User;
use App\Notifications\LoginCode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

// Kyle, 2026-12-14: after the password, everyone but the ICT Super Admin types a code emailed to them.

uses(DatabaseTransactions::class);

const EMAIL_SIGN_IN_PASSWORD = 'Correct-Horse-Battery-9';

beforeEach(function () {
    config(['mfa.enforce' => true, 'mfa.email_code_minutes' => 10]);
    Notification::fake();
});

function emailSignInUser(Role $role = Role::Cmo): User
{
    $user = $role === Role::VendorApplicant
        ? vendorUser(vendorOrg(), ['password' => EMAIL_SIGN_IN_PASSWORD])
        : caseUser($role, ['password' => EMAIL_SIGN_IN_PASSWORD]);
    RateLimiter::clear("login-code:{$user->id}:minute");
    RateLimiter::clear("login-code:{$user->id}:window");

    return $user;
}

/** The code in the newest LoginCode email to this user. */
function emailedCode(User $user): string
{
    $code = null;
    Notification::assertSentTo($user, LoginCode::class, function (LoginCode $n) use (&$code) {
        $code = $n->code;

        return true;
    });

    return (string) $code;
}

function signInWithPassword(User $user): TestResponse
{
    return test()->post('/login', ['email' => $user->email, 'password' => EMAIL_SIGN_IN_PASSWORD]);
}

it('sends a staff user an emailed code after the password and signs them in with it', function () {
    $user = emailSignInUser();

    signInWithPassword($user)->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    $code = emailedCode($user);

    $this->get(route('two-factor.login'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/email-code', false)
        ->where('email', mb_substr($user->email, 0, 1).'•••@'.explode('@', $user->email)[1])
        ->where('minutes', 10)
        ->where('sent', true));

    $before = session()->getId();
    $this->post(route('login.email-code.store'), ['code' => $code])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($before)
        ->and(session()->has('login.id'))->toBeFalse();
});

it('sends vendor users the emailed code too', function () {
    $vendor = emailSignInUser(Role::VendorApplicant);

    signInWithPassword($vendor)->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    $this->post(route('login.email-code.store'), ['code' => emailedCode($vendor)])->assertRedirect();
    $this->assertAuthenticatedAs($vendor);
});

it('keeps the authenticator challenge for the ICT Super Admin', function () {
    $admin = emailSignInUser(Role::SystemAdmin);

    signInWithPassword($admin)->assertRedirect(route('two-factor.login'));
    $this->get(route('two-factor.login'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/two-factor-challenge', false));

    Notification::assertNotSentTo($admin, LoginCode::class);
});

it('refuses an authenticator code on the authenticator form during an email sign-in', function () {
    $user = emailSignInUser();
    signInWithPassword($user);

    $this->post(route('two-factor.login.store'), ['code' => '123456'])->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

it('rejects a wrong code with a message and audits it', function () {
    $user = emailSignInUser();
    signInWithPassword($user);
    $code = emailedCode($user);

    $this->from(route('two-factor.login'))
        ->post(route('login.email-code.store'), ['code' => $code === '000000' ? '111111' : '000000'])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHasErrors(['code' => 'That code is not right. Check the email and try again.']);

    $this->assertGuest();
    expect(DB::table('audit_logs')->where('action', 'mfa.code_failed')->where('subject_id', (string) $user->id)->exists())->toBeTrue();
});

it('asks for a new code after 5 wrong attempts', function () {
    $user = emailSignInUser();
    signInWithPassword($user);
    $wrong = emailedCode($user) === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $i) {
        $this->post(route('login.email-code.store'), ['code' => $wrong]);
    }

    $this->post(route('login.email-code.store'), ['code' => $wrong])
        ->assertSessionHasErrors(['code' => 'Too many wrong codes. Send a new code to try again.']);
});

it('throttles the code step at 5 a minute', function () {
    $user = emailSignInUser();
    signInWithPassword($user);

    foreach (range(1, 5) as $i) {
        $this->post(route('login.email-code.store'), ['code' => '999999']);
    }

    $this->post(route('login.email-code.store'), ['code' => '999999'])->assertStatus(429);
});

it('resends a code once a minute', function () {
    $user = emailSignInUser();
    signInWithPassword($user);
    $this->travel(61)->seconds();
    Notification::fake();

    $this->post(route('login.email-code.resend'))
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHas('status', 'A new code has been sent.');
    Notification::assertSentTo($user, LoginCode::class);

    $this->post(route('login.email-code.resend'))
        ->assertSessionHasErrors('code');
});

it('restarts sign-in when the pending login is gone', function () {
    $this->post(route('login.email-code.store'), ['code' => '123456'])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'Your sign-in timed out. Sign in again.');
});

it('refuses the code step for an account disabled after the password', function () {
    $user = emailSignInUser();
    signInWithPassword($user);
    $code = emailedCode($user);
    $user->forceFill(['status' => User::STATUS_DISABLED])->save();

    $this->post(route('login.email-code.store'), ['code' => $code])->assertRedirect(route('login'));
    $this->assertGuest();
});

it('tells the user when the code email could not be sent', function () {
    Notification::swap(Mockery::mock(ChannelManager::class, function ($mock) {
        $mock->shouldReceive('send')->andThrow(new RuntimeException('mail server down'));
    }));
    $user = emailSignInUser();

    signInWithPassword($user)->assertRedirect(route('two-factor.login'));

    $this->get(route('two-factor.login'))->assertInertia(fn (Assert $page) => $page->component('auth/email-code', false)->where('sent', false));
});

it('never puts the code in a page prop', function () {
    $user = emailSignInUser();
    signInWithPassword($user);
    $code = emailedCode($user);

    $props = pageProps($this->get(route('two-factor.login'))->assertOk());

    // The page's own props, by key (a shared prop could hold any 6 digits by chance).
    expect($props)->not->toHaveKey('code')
        ->and(json_encode(array_intersect_key($props, array_flip(['email', 'minutes', 'resend_wait', 'sent', 'status']))))->not->toContain($code);
});

// Final review, 2026-12-14.
it('keeps the open code when the password is entered again inside the wait', function () {
    $user = emailSignInUser();
    signInWithPassword($user);
    $first = emailedCode($user);

    signInWithPassword($user)->assertRedirect(route('two-factor.login'));

    Notification::assertSentToTimes($user, LoginCode::class, 1);
    $this->post(route('login.email-code.store'), ['code' => $first]);
    $this->assertAuthenticatedAs($user);
});

it('lets the user send a new code at once after a failed send', function () {
    Notification::swap(Mockery::mock(ChannelManager::class, function ($mock) {
        $mock->shouldReceive('send')->andThrow(new RuntimeException('mail server down'));
    }));
    $user = emailSignInUser();
    signInWithPassword($user);

    $this->get(route('two-factor.login'))->assertInertia(fn (Assert $page) => $page->where('sent', false)->where('resend_wait', 0));
});

it('refuses the code step for a vendor whose organisation was deactivated after the password', function () {
    $user = emailSignInUser(Role::VendorApplicant);
    signInWithPassword($user);
    $code = emailedCode($user);
    $user->organisation->forceFill(['active' => false])->save();

    $this->post(route('login.email-code.store'), ['code' => $code])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', 'This account cannot sign in. Contact ICT.');
    $this->assertGuest();
});

it('does not count a sign-in finished with the emailed code as a failed sign-in', function () {
    config(['security.rate_limits.login.failed_per_ip' => 2]);
    $user = emailSignInUser();

    $this->post('/login', ['email' => 'a-'.Str::lower(Str::random(6)).'@example.test', 'password' => 'x'])->assertStatus(302);
    signInWithPassword($user);
    $this->post(route('login.email-code.store'), ['code' => emailedCode($user)]);
    $this->assertAuthenticatedAs($user);
    Auth::logout();

    // Only the one wrong password counts: a second is allowed, the third is not.
    $this->post('/login', ['email' => 'b-'.Str::lower(Str::random(6)).'@example.test', 'password' => 'x'])->assertStatus(302);
    $this->post('/login', ['email' => 'c@example.test', 'password' => 'x'])->assertStatus(429); // own file: expectThrottled lives in RateLimitTest
});
