<?php

namespace App\Workflow;

use App\Enums\CaseStatus;
use App\Models\CaseTransition;
use App\Models\ProcurementCase;

/**
 * Kyle, 2026-12-10: the short process, Vendor -> CMO -> Vendor, "until
 * further notice". One setting (workflow.cmo_only): T3 is off and T20 on
 * (TransitionRules), and the case page hides what the later units used.
 */
final class ShortProcess
{
    public const CONFIG = 'workflow.cmo_only';

    public static function on(): bool
    {
        return (bool) config(self::CONFIG);
    }

    /** A case that never went past the CMO: one that did finishes under the full process. */
    public static function covers(ProcurementCase $case): bool
    {
        return self::on() && ! CaseTransition::query()
            ->where('case_id', $case->getKey())
            ->where('to_status', CaseStatus::IN_REVIEW->value)
            ->exists();
    }

    /**
     * What the CMO still has to answer before Complete: 'priority', 'hardcopy'.
     * The T20 guard, the send actions and the page all use this.
     *
     * @return list<string>
     */
    public static function unanswered(ProcurementCase $case): array
    {
        return array_values(array_filter([
            $case->priority === null ? 'priority' : null,
            $case->hardcopyAnswered() ? null : 'hardcopy',
        ]));
    }
}
