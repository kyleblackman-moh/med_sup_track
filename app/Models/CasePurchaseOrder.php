<?php

namespace App\Models;

use App\Enums\DeliveryState;
use App\Enums\OrderKind;
use App\Models\Concerns\BelongsToCase;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A purchase order already placed. Outstanding quantity is computed. */
class CasePurchaseOrder extends Model
{
    use BelongsToCase;

    /** Mirrors the database default. Kyle, 2026-12-09: quantity_delivered has none (free text). */
    protected $attributes = [
        'order_kind' => 'ORIGINAL_TENDER',
    ];

    /**
     * Applicant-supplied columns only. case_id is set through the case relation;
     * order_kind (Kyle, 2026-11-27) by the payload section the row was saved in.
     */
    protected $fillable = [
        'sort_order',
        'award_id', // AD_HOC: checked against the case's award rows by SaveRequisition
        'supplier_name',
        'po_number',
        'quantity_ordered',
        'ordered_on',
        'quantity_delivered',
        'delivery_eta',    // kept; no longer written by the request form (2026-11-23)
        'delivery_status', // free text; kept, no longer written by the request form (2026-11-23)
        'delivery_state',  // Kyle, 2026-11-23: the Delivery Status dropdown
        'delivery_date',
        'pack_size',     // Kyle, 2026-11-25: optional free text, e.g. "Boxes of 28 Tablets"
        'delivery_note', // Kyle, 2026-11-25: optional free text, e.g. "Variation of tender in progress"
        'remarks',       // Kyle, 2026-12-11: optional free text, asked for with a tick on the row
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'award_id' => 'integer',
            // Kyle, 2026-12-09: Qty Ordered and Qty Delivered are free text (no cast).
            'ordered_on' => 'date',
            'delivery_eta' => 'date',
            'delivery_state' => DeliveryState::class,
            'delivery_date' => 'date',
            'order_kind' => OrderKind::class,
        ];
    }

    /** The award row this order was placed against (AD_HOC). */
    public function award(): BelongsTo
    {
        return $this->belongsTo(CaseTenderAward::class, 'award_id')->withoutGlobalScopes();
    }

    /**
     * quantity_ordered - quantity_delivered (blank delivered counts as 0). Kyle, 2026-12-08: never below
     * zero. Kyle, 2026-12-09: the quantities are free text, so it is worked out only when both are plain
     * numbers (thousands commas allowed); otherwise there is none.
     */
    public function quantityOutstanding(): ?string
    {
        $ordered = self::number($this->quantity_ordered);
        $delivered = trim((string) $this->quantity_delivered) === '' ? '0' : self::number($this->quantity_delivered);
        if ($ordered === null || $delivered === null) {
            return null;
        }

        $outstanding = Decimal::round2(Decimal::sub($ordered, $delivered));

        return Decimal::compare($outstanding, '0') < 0 ? '0.00' : $outstanding;
    }

    /** A typed quantity as a plain number ("3,000" is "3000"); null when it is blank or has words in it. */
    public static function number(?string $value): ?string
    {
        $plain = str_replace(',', '', trim((string) $value));

        return preg_match('/^\d+(\.\d+)?$/', $plain) === 1 ? $plain : null;
    }
}
