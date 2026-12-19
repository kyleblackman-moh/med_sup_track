<?php

namespace App\Notifications\Vendor;

/** Kyle, 2026-12-10: the CMO sent the signed letter from the case page (or a new file for it). */
final class VendorLetterIssued extends VendorNotification
{
    public function event(): string
    {
        return 'vendor_letter_issued';
    }

    protected function subject(): string
    {
        return 'Non-Objection Letter for '.$this->reference();
    }

    protected function sentence(): string
    {
        return 'The non-objection letter for '.$this->reference().' is ready to download.';
    }
}
