<?php

use App\Enums\Role;
use App\Notifications\AccountActivation;
use App\Notifications\LoginCode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;

// Kyle, 2026-12-17: the branded activation and sign-in code emails.

uses(DatabaseTransactions::class);

/** The email as it leaves the app: its HTML and plain text parts. */
function sentParts(object $user, object $notification): array
{
    config(['mail.default' => 'array']);
    $user->notifyNow($notification);
    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    return [$message->getSubject(), $message->getHtmlBody(), $message->getTextBody()];
}

it('sends the activation email with the Ministry header, the rules, the button and the link to copy', function () {
    $url = 'https://app.test/activate/7?expires=1&signature=abc&token=xyz';
    [$subject, $html, $text] = sentParts(caseUser(Role::Cmo), new AccountActivation($url, 48));

    expect($subject)->toBe('Activate Your Account for '.config('app.name'))
        ->and($html)->toContain('Ministry of Health &middot; Trinidad &amp; Tobago')
        ->toContain('>Activation</td>')
        ->toContain('we will email you a 6-digit code')
        ->toContain('works once and expires in 48 hours')
        ->and(substr_count($html, e($url)))->toBe(2) // the button and the box to copy
        ->and($text)->toContain($url)->toContain('48 hours');
});

it('tells the ICT Super Admin about the authenticator app instead of a code', function () {
    [, $html, $text] = sentParts(caseUser(Role::SystemAdmin), new AccountActivation('https://app.test/a', 48));

    expect($html)->toContain('authenticator app')->not->toContain('6-digit')
        ->and($text)->toContain('authenticator app')->not->toContain('6-digit');
});

it('sends the sign-in code email with the code whole, its expiry and no link', function () {
    config(['mfa.email_code_minutes' => 10]);
    $expires = CarbonImmutable::parse('2026-12-17 18:05:00', 'UTC');
    [$subject, $html, $text] = sentParts(caseUser(Role::Cmo), new LoginCode('042917', $expires));

    expect($subject)->toBe('Your Sign-In Code')
        ->and($html)->toContain('>Sign-In Code</td>')->toContain('>042917</div>')
        ->toContain('10 minutes')->toContain('2:05 pm')->toContain('tell ICT')
        ->not->toContain('<a ')
        ->and($text)->toContain('042917')->toContain('10 minutes')->not->toContain('http');
});
