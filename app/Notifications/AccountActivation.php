<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\MfaEnforcement;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * IT-ADMIN: the email a new account (or a resend) gets: a single-use, signed
 * activation link (AccountActivations) that opens the Activate Account page,
 * where the person chooses their own password. No password is ever shown or
 * emailed. Sent synchronously so the admin is told at once if it failed.
 */
class AccountActivation extends Notification
{
    use Queueable;

    public function __construct(public readonly string $url, public readonly int $hours) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Activate Your Account for '.config('app.name'))
            ->line('An account has been set up for you. Choose your password to activate it. '.(
                // Kyle, 2026-12-14: the ICT Super Admin uses an authenticator app; everyone else an emailed code.
                $notifiable instanceof User && MfaEnforcement::usesAuthenticator($notifiable)
                    ? 'You will then set up an authenticator app when you first sign in.'
                    : 'Each time you sign in, we will email you a 6-digit code to finish signing in.'
            ))
            ->action('Activate Your Account', $this->url)
            ->line("This link works once and expires in {$this->hours} hours. If it has expired, ask your administrator to send a new one.");
    }
}
