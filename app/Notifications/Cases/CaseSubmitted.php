<?php

namespace App\Notifications\Cases;

use App\Workflow\StageWording;

/** NOTIF-1: a request was submitted (to intake and the CMO; never the PS office). Action. */
final class CaseSubmitted extends StaffCaseNotification
{
    protected string $kind = self::ACTION;

    /** Kyle, 2026-12-04: the detail word for a case the vendor retracted and has now re-submitted. */
    public const RESUBMITTED = 'resubmitted';

    /** Kyle, 2026-12-03 (Group F): a move to a unit. */
    protected function unit(): ?string
    {
        return StageWording::CMO_OFFICE;
    }

    public function event(): string
    {
        return 'case_submitted';
    }

    protected function staffSubject(): string
    {
        return 'Request '.$this->reference().($this->detail === self::RESUBMITTED ? ' Re-submitted' : ' Submitted');
    }

    protected function staffLine(): string
    {
        return $this->detail === self::RESUBMITTED
            ? 'A retracted request has been re-submitted and is waiting for intake.'
            : 'A request has been submitted and is waiting for intake.';
    }
}
