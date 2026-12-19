<?php

namespace App\Notifications\Cases;

/**
 * NOTIF-1, NOTIF-2: the case reached a review unit; detail is the unit (Technocrats,
 * CAB). Kyle, 2026-12-03 (Groups C, F): every active member of the unit has an
 * assignment row, so each one is sent this. Action.
 */
final class CaseAssigned extends StaffCaseNotification
{
    protected string $kind = self::ACTION;

    /** Kyle, 2026-12-03 (Group F): a move to a unit. */
    protected function unit(): ?string
    {
        return $this->detail;
    }

    public function event(): string
    {
        return 'case_assigned';
    }

    protected function staffSubject(): string
    {
        return 'Case '.$this->reference().' Is Now With '.($this->detail ?? 'Your Unit');
    }

    protected function staffLine(): string
    {
        return 'Anyone in the unit can record its part. The latest one recorded counts.';
    }
}
