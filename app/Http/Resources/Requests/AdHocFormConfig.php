<?php

namespace App\Http\Resources\Requests;

use App\Enums\DeliveryState;
use App\Enums\RfqAudience;
use App\Enums\VariationChange;
use App\Enums\VariationKind;
use App\Submissions\FormWording;
use App\Submissions\RequisitionRules;
use App\Submissions\VariationChecks;

/**
 * What the AD_HOC form (slice F2) needs to lay itself out: option labels, row
 * caps and text limits. Display only: the server re-validates every save
 * (RequisitionRules) and decides readiness (RequestSections).
 */
final class AdHocFormConfig
{
    public static function for(): array
    {
        return [
            // V2-3: no tender outcome options; awards and orders never depend on the outcome.
            'options' => [
                'rfq_audience' => [
                    ['value' => RfqAudience::ALL_REGISTERED->value, 'label' => RfqAudience::ALL_REGISTERED->label()],
                    ['value' => RfqAudience::SPECIFIED->value, 'label' => RfqAudience::SPECIFIED->label()],
                ],
                // Kyle, 2026-11-30: the Variation Type list of both variation tables.
                'variation_type' => array_map(
                    // Kyle, 2026-11-30: is_price lets the requested table offer only the kind's types.
                    fn (VariationChange $c) => ['value' => $c->value, 'label' => $c->label(), 'is_price' => $c->isPrice()],
                    VariationChange::cases(),
                ),
                // Kyle, 2026-11-29: the Tender Variation buttons.
                'variation_kind' => array_map(
                    fn (VariationKind $k) => ['value' => $k->value, 'label' => $k->label()],
                    VariationKind::cases(),
                ),
                // 2026-11-24: the order row's Delivery Status dropdown, labelled by the enum.
                'delivery_state' => array_map(
                    fn (DeliveryState $s) => ['value' => $s->value, 'label' => $s->label()],
                    DeliveryState::cases(),
                ),
            ],
            // Kyle, 2026-11-30: the assessment questions, in order (VariationChecks).
            'assessment_checks' => array_map(
                fn (string $key, array $c) => ['key' => $key, 'question' => $c['question'], 'explain_on' => $c['explain_on']],
                array_keys(VariationChecks::CHECKS),
                VariationChecks::CHECKS,
            ),
            'row_caps' => RequisitionRules::ROW_CAPS,
            'max_lengths' => [
                'clinical_note' => 2000,
                'additional_notes' => 2000, // Kyle, 2026-11-30
                'variation_reason' => 2000, // Kyle, 2026-11-30
                'variation_assessment' => 2000,
                'assessment_note' => VariationChecks::NOTE_MAX,
                'variation_recommendation' => 2000,
                'variation_conditions' => 2000,
                'price_note' => 1000,
                'reason_accepted_excluded' => 500,
                'lead_time_days' => 50, // Kyle, 2026-11-29: free text
            ],
            // FORM-SAVE-1: the form's fixed notices, worded by the server (the browser only shows them).
            'messages' => [
                'leave_unsaved' => FormWording::LEAVE_UNSAVED,
                'type_saved_others_pending' => FormWording::TYPE_SAVED_OTHERS_PENDING,
            ],
        ];
    }
}
