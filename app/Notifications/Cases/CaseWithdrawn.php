<?php

namespace App\Notifications\Cases;

use App\Notifications\Channels\CaseDatabaseChannel;

/**
 * NOTIF-2: the vendor withdrew a submitted case (to the CMO). Info (no action
 * needed), but an email as well as the bell (Kyle, 2026-12-19). $detail is the
 * label of the status it was withdrawn from, so the CMO sees at once when a
 * non-objection had already been granted. Never carries the vendor's reason.
 */
final class CaseWithdrawn extends StaffCaseNotification
{
    protected string $kind = self::INFO;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [CaseDatabaseChannel::class, 'mail'];
    }

    public function event(): string
    {
        return 'case_withdrawn';
    }

    protected function staffSubject(): string
    {
        return 'Request '.$this->reference().' Withdrawn';
    }

    protected function staffLine(): string
    {
        return 'The vendor has withdrawn this request.'
            .($this->detail !== null ? ' Its status before: '.$this->detail.'.' : '')
            .' The reason is on the case.';
    }
}
