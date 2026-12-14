<?php

namespace App\Notifications;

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

        return (new MailMessage)
            ->subject('Your Sign-In Code')
            ->line('Use this code to finish signing in to '.config('app.name').':')
            ->line("**{$this->code}**")
            ->line("It works once and expires at {$until} (Port of Spain time).")
            ->line("If this wasn't you, change your password and tell ICT.");
    }
}
