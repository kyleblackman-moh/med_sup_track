<?php

namespace App\Submissions;

use App\Models\ProcurementCase;

/** Kyle, 2026-12-04: the outcome of RetractCase::handle. Not matched = the neutral message. */
final readonly class RetractResult
{
    public function __construct(
        public ?ProcurementCase $case,
        public bool $matched,
    ) {}
}
