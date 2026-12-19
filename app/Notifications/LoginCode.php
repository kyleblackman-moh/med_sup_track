<?php

namespace App\Notifications;

use App\Accounts\LoginCodes;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Kyle, 2026-12-14: the emailed sign-in code. Sent at once (not queued), so
 * the person waiting on the code page gets it in seconds. No links.
 */
class LoginCode extends Notification
{
    public const TIMEZONE = 'America/Port_of_Spain';

    public function __construct(public readonly string $code, public readonly CarbonInterface $expiresAt) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $until = $this->expiresAt->copy()->setTimezone(self::TIMEZONE)->format('g:i a');

        $subject = 'Your Sign-In Code';

        // Kyle, 2026-12-17: the branded email, with a plain text copy for mail programs that show no HTML.
        return (new MailMessage)
            ->subject($subject)
            ->view(['emails.login-code', 'emails.login-code-text'], ['subject' => $subject, 'code' => $this->code, 'minutes' => LoginCodes::minutes(), 'until' => $until]);
    }
}
