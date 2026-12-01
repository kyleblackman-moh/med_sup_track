<?php

namespace App\Enums;

/** Kyle, 2026-11-30: an answer to one of the assessment questions (VariationChecks). */
enum AssessmentAnswer: string
{
    case YES = 'YES';
    case NO = 'NO';
    case NA = 'NA';

    public function label(): string
    {
        return match ($this) {
            self::YES => 'Yes',
            self::NO => 'No',
            self::NA => 'N/A',
        };
    }
}
