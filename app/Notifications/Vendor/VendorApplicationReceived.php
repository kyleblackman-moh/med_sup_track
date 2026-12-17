<?php

namespace App\Notifications\Vendor;

/** Kyle, 2026-12-16: a receipt to the person who submitted (or re-submitted) the application. */
final class VendorApplicationReceived extends VendorNotification
{
    public function event(): string
    {
        return 'vendor_submitted';
    }

    protected function subject(): string
    {
        return 'Application '.$this->reference().' Received';
    }

    protected function sentence(): string
    {
        return 'Your application '.$this->reference().' was received by the Ministry.';
    }
}
