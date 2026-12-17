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
        $subject = 'Activate Your Account for '.config('app.name');
        // Kyle, 2026-12-14: the ICT Super Admin uses an authenticator app; everyone else an emailed code.
        $signIn = $notifiable instanceof User && MfaEnforcement::usesAuthenticator($notifiable)
            ? 'You will set up an authenticator app when you first sign in.'
            : 'Each time you sign in, we will email you a 6-digit code to finish signing in.';

        // Kyle, 2026-12-17: the branded email, with a plain text copy for mail programs that show no HTML.
        return (new MailMessage)
            ->subject($subject)
            ->view(['emails.activation', 'emails.activation-text'], ['subject' => $subject, 'signIn' => $signIn, 'hours' => $this->hours, 'url' => $this->url]);
    }
}
