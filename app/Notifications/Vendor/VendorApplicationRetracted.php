<?php

namespace App\Notifications\Vendor;

/** The vendor's own retraction went through: a confirmation to the submitter. No reason, nothing internal. */
final class VendorApplicationRetracted extends VendorNotification
{
    public function event(): string
    {
        return 'vendor_retracted';
    }

    protected function subject(): string
    {
        return 'Application '.$this->reference().' retracted';
    }

    protected function sentence(): string
    {
        return 'Your application has been retracted. Make your changes and re-submit it when ready.';
    }
}
