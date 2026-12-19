<?php

use App\Accounts\KnownDevices;
use App\Enums\Role;
use App\Notifications\LoginCode;
use App\Notifications\NewDeviceSignIn;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Notification;

// Kyle, 2026-12-16: an email when an account is signed in to from a new device.

uses(DatabaseTransactions::class);

beforeEach(function () {
    Notification::fake();
    $this->user = caseUser(Role::Cmo);
});

/** Sign in on a browser holding this cookie; returns the cookie it is given. */
function signInWith(mixed $user, ?string $cookie): string
{
    $request = Request::create('/login', 'POST', [], $cookie === null ? [] : [KnownDevices::COOKIE => $cookie]);
    (new KnownDevices($request))->onLogin(new Login('web', $user, false));

    return Cookie::queued(KnownDevices::COOKIE)->getValue();
}

it('emails the person on a new device, and not again on the same one', function () {
    $cookie = signInWith($this->user, null);
    signInWith($this->user, $cookie);

    Notification::assertSentToTimes($this->user, NewDeviceSignIn::class, 1);
});

it('knows each account on a shared computer separately', function () {
    $other = caseUser(Role::Cmo);
    $cookie = signInWith($this->user, null);
    $cookie = signInWith($other, $cookie);
    signInWith($this->user, $cookie);

    Notification::assertSentToTimes($this->user, NewDeviceSignIn::class, 1);
    Notification::assertSentToTimes($other, NewDeviceSignIn::class, 1);
});

it('treats a damaged cookie as a new device', function () {
    signInWith($this->user, 'not;a-list');

    Notification::assertSentToTimes($this->user, NewDeviceSignIn::class, 1);
});

it('is hooked to the real sign-in: email code, cookie, then quiet the next time', function () {
    $signIn = function () {
        $this->post('/login', ['email' => $this->user->email, 'password' => 'password']);
        $code = Notification::sent($this->user, LoginCode::class)->last()?->code;
        $response = $this->post(route('login.email-code.store'), ['code' => $code]);
        $this->assertAuthenticatedAs($this->user);

        return $response;
    };

    $response = $signIn();
    $response->assertCookie(KnownDevices::COOKIE, (string) $this->user->id);
    expect($response->getCookie(KnownDevices::COOKIE)->isHttpOnly())->toBeTrue();
    Notification::assertSentToTimes($this->user, NewDeviceSignIn::class, 1);

    $this->post('/logout');
    $this->travel(5)->minutes();
    $this->withCookie(KnownDevices::COOKIE, (string) $this->user->id);
    $signIn();
    Notification::assertSentToTimes($this->user, NewDeviceSignIn::class, 1);
});

it('says when in Port of Spain time and on what, with no link', function () {
    $mail = (new NewDeviceSignIn(1, CarbonImmutable::parse('2026-12-16 18:05:00', 'UTC'), 'Edge on Windows'))->toMail($this->user);
    $text = implode("\n", $mail->introLines);

    expect($text)->toContain('16 Dec 2026, 2:05 pm')->toContain('Edge on Windows')
        ->and($mail->actionUrl)->toBeNull();
});

it('names the browser in fixed words only', function (string $agent, string $name) {
    expect(KnownDevices::describe($agent))->toBe($name);
})->with([
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36 Edg/140.0', 'Edge on Windows'],
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1', 'Safari on iPhone'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36', 'Chrome on Mac'],
    ['<b>call 555</b>', 'An unknown browser'],
    ['', 'An unknown browser'],
]);
