<?php

namespace App\Notifications\Cases;

use App\Notifications\Channels\CaseDatabaseChannel;

/**
 * Kyle, 2026-12-04: the vendor retracted a submitted case. Told: the CMO's
 * Office and every unit that held the file. $detail is the unit that no longer
 * has it (a fixed unit name from StageWording); null for the CMO's Office,
 * whose unit line ends at "by the vendor". The item is named only in the unit
 * line (Group F); the staff line stays generic. Never carries the retraction reason.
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

    /**
     * Group F rule: only the unit line names the item. "Case {ref} ({item}) has been
     * retracted by the vendor and is no longer with {unit}."; the CMO's Office (no
     * unit) gets the sentence without the "no longer with" part.
     */
    public function unitLine(): ?string
    {
        return 'Case '.$this->reference().($this->item !== null ? ' ('.$this->item.')' : '')
            .' has been retracted by the vendor'.($this->detail !== null ? ' and is no longer with '.$this->detail : '').'.';
    }

    protected function staffLine(): string
    {
        return 'The vendor has retracted this request.';
    }
}
