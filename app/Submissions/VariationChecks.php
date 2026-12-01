<?php

namespace App\Submissions;

use App\Enums\AssessmentAnswer;
use App\Models\CaseRequisition;

/**
 * Kyle, 2026-11-30: Assessment of the Proposed Variation as questions. The
 * template's seven considerations, each answered Yes, No or N/A; the answer
 * that needs a reason (explain_on) opens a short note, which is then required.
 * For "still compliant" and "has the approvals" a No needs explaining; for the
 * rest a Yes does. The assessment text box stays as the overall assessment
 * (optional). The form shows the same list (variation-assessment-section.tsx).
 */
final class VariationChecks
{
    /** @var array<string, array{question: string, explain_on: string}> */
    public const CHECKS = [
        'quality' => [
            'question' => 'Does the proposed change affect the item’s quality, formulation, safety, efficacy, performance or intended use?',
            'explain_on' => 'YES',
        ],
        'compliance' => [
            'question' => 'Does the proposed item remain compliant with the tender specifications and applicable requirements?',
            'explain_on' => 'NO',
        ],
        'approvals' => [
            'question' => 'Does the proposed manufacturer, manufacturing site, country of origin, brand or product have the required approvals / registrations?',
            'explain_on' => 'NO',
        ],
        'packaging' => [
            'question' => 'Does the proposed change affect packaging, labelling, storage conditions, shelf life or distribution requirements?',
            'explain_on' => 'YES',
        ],
        'supply' => [
            'question' => 'Does the proposed change affect the price, delivery lead time, availability or continuity of supply?',
            'explain_on' => 'YES',
        ],
        'evaluation' => [
            'question' => 'Are samples, technical evaluation or end-user / institutional assessment required or completed?',
            'explain_on' => 'YES',
        ],
        'other' => [
            'question' => 'Are there any other operational, clinical, regulatory, contractual or procurement considerations?',
            'explain_on' => 'YES',
        ],
    ];

    /** The case_requisitions columns: an answer and a note per question. */
    public const FIELDS = [
        'assess_quality', 'assess_quality_note',
        'assess_compliance', 'assess_compliance_note',
        'assess_approvals', 'assess_approvals_note',
        'assess_packaging', 'assess_packaging_note',
        'assess_supply', 'assess_supply_note',
        'assess_evaluation', 'assess_evaluation_note',
        'assess_other', 'assess_other_note',
    ];

    public const NOTE_MAX = 500;

    public const ANSWER_NEEDED = 'Answer: :question';

    public const NOTE_NEEDED = 'Explain the :answer answer: :question';

    public static function answerField(string $key): string
    {
        return "assess_{$key}";
    }

    public static function noteField(string $key): string
    {
        return "assess_{$key}_note";
    }

    /** Whether the saved answer to $key needs a note. */
    public static function needsNote(string $key, ?string $answer): bool
    {
        return $answer !== null && $answer === (self::CHECKS[$key]['explain_on'] ?? null);
    }

    /**
     * Missing answers, and missing notes where the answer needs one.
     *
     * @param  callable(string, string): void  $add
     */
    public static function check(CaseRequisition $r, callable $add): void
    {
        foreach (self::CHECKS as $key => $check) {
            $answer = self::answer($r, $key);
            if ($answer === null) {
                $add('requisition.'.self::answerField($key), strtr(self::ANSWER_NEEDED, [':question' => $check['question']]));

                continue;
            }
            if (self::needsNote($key, $answer->value) && trim((string) $r->{self::noteField($key)}) === '') {
                $add('requisition.'.self::noteField($key), strtr(self::NOTE_NEEDED, [':answer' => $answer->label(), ':question' => $check['question']]));
            }
        }
    }

    /** Whether any question has an answer (the section counts as started). */
    public static function anyAnswered(CaseRequisition $r): bool
    {
        foreach (array_keys(self::CHECKS) as $key) {
            if (self::answer($r, $key) !== null) {
                return true;
            }
        }

        return false;
    }

    public static function answer(CaseRequisition $r, string $key): ?AssessmentAnswer
    {
        $value = $r->{self::answerField($key)};

        return $value instanceof AssessmentAnswer ? $value : AssessmentAnswer::tryFrom((string) $value);
    }
}
