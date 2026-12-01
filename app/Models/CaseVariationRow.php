<?php

namespace App\Models;

use App\Enums\VariationChange;
use App\Enums\VariationRowKind;
use App\Models\Concerns\BelongsToCase;
use Illuminate\Database\Eloquent\Model;

/**
 * Slice V2-5: one row of Subsequently Approved by MoH (Kyle, 2026-11-30: on a Yes answer only,
 * any type). Mirrors CaseTenderAward: saved row by row
 * on the row id (SaveRequisition), ordered by sort_order.
 */
class CaseVariationRow extends Model
{
    use BelongsToCase;

    /** Applicant-supplied columns only. case_id is set through the case relation. */
    protected $fillable = [
        'sort_order',
        'variation_type',
        'existing_detail',
        'proposed_detail',
        'effective_detail', // "Effective Date / Application P.O.", free text (max 100); rows before 2026-11-30 only
        // Kyle, 2026-11-30: the template's columns, for both kinds (kind is set by the save, never filled).
        'supplier_name',
        'correspondence_date',
        'variation_type_other',
        'effective_date',
        'applicable_po',
        'remarks',
    ];

    /**
     * Kyle, 2026-11-30: the Variation Type as people read it: the list's label,
     * Other's description, or (rows saved before today) the text as typed.
     */
    public function typeLabel(): ?string
    {
        $type = trim((string) $this->variation_type);
        if ($type === '') {
            return null;
        }
        $change = VariationChange::tryFrom($type);
        if ($change === VariationChange::OTHER) {
            $other = trim((string) $this->variation_type_other);

            return $other !== '' ? $other : $change->label();
        }

        return $change?->label() ?? $type;
    }

    /**
     * Kyle, 2026-11-30: the change as read in Approval Sought and the letter:
     * "from Allergan Inc. to AbbVie Ltd." with an Existing Detail, else the
     * Proposed Variation Detail alone (rows saved before the split). Null when
     * neither was entered.
     */
    public function changeText(): ?string
    {
        $existing = trim((string) $this->existing_detail);
        $proposed = trim((string) $this->proposed_detail);

        return match (true) {
            $existing !== '' && $proposed !== '' => "from {$existing} to {$proposed}",
            $proposed !== '' => $proposed,
            $existing !== '' => "from {$existing}",
            default => null,
        };
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'kind' => VariationRowKind::class,
            'correspondence_date' => 'date',
            'effective_date' => 'date',
        ];
    }
}
