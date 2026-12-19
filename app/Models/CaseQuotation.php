<?php

namespace App\Models;

use App\Enums\PreviousPriceMaintained;
use App\Enums\TechnicalStatus;
use App\Models\Concerns\BelongsToCase;
use App\Support\Decimal;
use App\Support\QuotationPrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One supplier quotation. Excluded quotations are kept. Totals are computed,
 * never stored. The VAT rate is per-row data (vat_rate, a percentage):
 * Kyle, 2026-12-02, typed on the request form too (QuotationPrice).
 */
class CaseQuotation extends Model
{
    use BelongsToCase;

    /** Mirrors the database defaults, so unsaved models read the same values. */
    protected $attributes = [
        'currency' => 'TTD',
        'previous_price_maintained' => 'UNKNOWN',
        'is_recommended' => false,
        'technical_status' => 'PENDING',
        'considered' => true,
        'charges_vat' => false,
    ];

    /**
     * Applicant-supplied columns only. NOT fillable:
     * - case_id: set through the case relation;
     * - technical_status, technical_status_set_by, technical_status_set_at:
     *   set by MOH staff, never by the vendor.
     */
    protected $fillable = [
        'sort_order',
        'supplier_name',
        'manufacturer',
        'brand',
        'unit_price',
        'currency',
        'vat_rate',
        'quantity_offered',
        'lead_time_days',
        'minimum_order_quantity',
        'price_valid_until',
        'quantity_available_now',
        'previous_price_maintained',
        'reason_accepted_excluded',
        'is_recommended',
        'recommended_quantity',
        'considered',
        // Slice V2-1.
        'ex_stock',
        'country_of_origin',
        'country_of_manufacture', // Kyle, 2026-12-02
        'remarks',
        // Kyle, 2026-11-29: whether VAT is charged on this quotation.
        'charges_vat',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'unit_price' => 'decimal:4',
            'vat_rate' => 'decimal:2',
            'quantity_offered' => 'decimal:2',
            // Kyle, 2026-11-29: free text ("2-3 weeks"); whole numbers saved before read as text.
            'lead_time_days' => 'string',
            'minimum_order_quantity' => 'decimal:2',
            'price_valid_until' => 'date',
            'quantity_available_now' => 'decimal:2',
            'previous_price_maintained' => PreviousPriceMaintained::class,
            'is_recommended' => 'boolean',
            'recommended_quantity' => 'decimal:2',
            'considered' => 'boolean',
            'ex_stock' => 'boolean',
            'charges_vat' => 'boolean',
            'technical_status' => TechnicalStatus::class,
            'technical_status_set_at' => 'datetime',
        ];
    }

    public function technicalStatusSetBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technical_status_set_by');
    }

    /** unit_price x quantity_offered, 2 decimals. */
    public function offeredTotal(): ?string
    {
        return $this->lineTotal($this->quantity_offered);
    }

    /** unit_price x recommended_quantity, 2 decimals; null without a recommended quantity. */
    public function recommendedTotal(): ?string
    {
        return $this->lineTotal($this->recommended_quantity);
    }

    /** VAT on the (rounded) recommended total at this row's rate; null without a rate. */
    public function recommendedVatAmount(): ?string
    {
        $total = $this->recommendedTotal();

        if ($total === null || $this->vat_rate === null) {
            return null;
        }

        return Decimal::round2(Decimal::div(Decimal::mul($total, $this->vat_rate), '100'));
    }

    public function recommendedTotalIncludingVat(): ?string
    {
        $vat = $this->recommendedVatAmount();

        return $vat === null ? null : Decimal::round2(Decimal::add($this->recommendedTotal(), $vat));
    }

    /** Kyle, 2026-11-23: the request form row's Subtotal (Quantity x Unit Price, 2 dp); null until both are entered. */
    public function subtotal(): ?string
    {
        return $this->price()['subtotal'] ?? null;
    }

    /** The row's VAT at its typed VAT % (vat_rate), on the rounded subtotal; 0.00 without one. */
    public function vatAmount(): ?string
    {
        return $this->price()['vat'] ?? null;
    }

    /** Subtotal + VAT. */
    public function totalPrice(): ?string
    {
        return $this->price()['total'] ?? null;
    }

    /** @return array{subtotal: string, vat: string, total: string}|null */
    private function price(): ?array
    {
        // Kyle, 2026-12-02: the VAT % typed on the quotation (the old tick, charges_vat, is no longer read).
        return QuotationPrice::compute($this->quantity_offered, $this->unit_price, $this->vat_rate === null ? null : (string) $this->vat_rate);
    }

    /**
     * Kyle, 2026-12-15: the price of what is recommended: the Qty Recommended, or the
     * whole Qty (Bid) when none is typed.
     *
     * @return array{subtotal: string, vat: string, total: string}|null
     */
    public function recommendedPrice(): ?array
    {
        return QuotationPrice::compute($this->quantityToBuy(), $this->unit_price, $this->vat_rate === null ? null : (string) $this->vat_rate);
    }

    /** The Qty Recommended, else the Qty (Bid). */
    public function quantityToBuy(): ?string
    {
        return $this->recommended_quantity ?? $this->quantity_offered;
    }

    private function lineTotal(?string $quantity): ?string
    {
        if ($quantity === null || $this->unit_price === null) {
            return null;
        }

        return Decimal::round2(Decimal::mul($this->unit_price, $quantity));
    }
}
