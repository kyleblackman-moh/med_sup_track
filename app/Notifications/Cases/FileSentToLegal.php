<?php

namespace App\Notifications\Cases;

use App\Workflow\StageWording;

/** NOTIF-2: the file reached Legal (WITH_LEGAL): the assigned officer, else every legal.confirm holder. Action. */
final class FileSentToLegal extends StaffCaseNotification
{
    protected string $kind = self::ACTION;

    /** Kyle, 2026-12-03 (Group F): a move to a unit. */
    protected function unit(): ?string
    {
        return StageWording::LEGAL_UNIT;
    }

    public function event(): string
    {
        return 'file_with_legal';
    }

    protected function staffSubject(): string
    {
        return 'File '.$this->reference().' Sent to Legal';
    }

    protected function staffLine(): string
    {
        return 'A file has been sent to Legal to confirm the contract.';
    }
}
