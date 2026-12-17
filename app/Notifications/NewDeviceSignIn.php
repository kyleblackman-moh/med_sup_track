<?php

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kyle, 2026-12-16: a security email about the user's own account, to that user
 * only: it was signed in to from a new device (App\Accounts\KnownDevices). No links.
 */
final class NewDeviceSignIn extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param  string  $device  KnownDevices::describe, fixed words only */
    public function __construct(public readonly int $userId, public readonly CarbonInterface $at, public readonly string $device)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $at = $this->at->copy()->setTimezone(LoginCode::TIMEZONE);

        return (new MailMessage)
            ->subject('New Sign-In to Your Account')
            ->line('Your '.config('app.name').' account was signed in to from a new device.')
            ->line("**When:** {$at->format('j M Y, g:i a')} (Port of Spain time)")
            ->line("**Device:** {$this->device}")
            ->line('If this was you, there is nothing to do.')
            ->line("If this wasn't you, change your password now and tell ICT.");
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Notification failed', ['notification' => self::class, 'user_id' => $this->userId, 'exception' => $exception::class]);
    }
}
