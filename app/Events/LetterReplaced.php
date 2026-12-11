<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Kyle, 2026-12-10: the vendor can now see a new file for an issued letter (dispatched after commit by CaseSends). */
class LetterReplaced
{
    use Dispatchable;

    public function __construct(public readonly string $caseId) {}
}
