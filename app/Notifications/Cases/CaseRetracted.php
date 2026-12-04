<?php

namespace App\Notifications\Cases;

use App\Notifications\Channels\CaseDatabaseChannel;

/**
 * Kyle, 2026-12-04: the vendor retracted a submitted case. Told: the CMO's
 * Office and every unit that held the file. $detail is the unit that no longer
 * has it (a fixed unit name from StageWording); null for the CMO's Office,
 * whose line ends at "by the vendor". Never carries the retraction reason.
 * Info (no action needed), but an email as well as the bell, as the units need to hear.
 */
final class CaseRetracted extends StaffCaseNotification
{
    protected string $kind = self::INFO;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [CaseDatabaseChannel::class, 'mail'];
    }

    public function event(): string
    {
        return 'case_retracted';
    }

    protected function staffSubject(): string
    {
        return 'Request '.$this->reference().' Retracted';
    }

    protected function staffLine(): string
    {
        return 'Case '.$this->reference().($this->item !== null ? ' ('.$this->item.')' : '')
            .' has been retracted by the vendor'.($this->detail !== null ? ' and is no longer with '.$this->detail : '').'.';
    }
}
