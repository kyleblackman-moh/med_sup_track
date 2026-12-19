<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-07, data only: "Tender - Variation" becomes "Variation of
 * Tender" and "Tender - Excess" becomes "Excess Tender", and Variation of
 * Tender is listed before Excess Tender. ProcurementTypeSeeder matches. Rows
 * are matched by code; a missing row is left alone.
 */
return new class extends Migration
{
    /** code => [new name, new sort_order, old name, old sort_order] */
    private const TYPES = [
        'TENDER_VARIATION' => ['Variation of Tender', 40, 'Tender - Variation', 50],
        'TENDER_EXCESS' => ['Excess Tender', 50, 'Tender - Excess', 40],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $code => [$name, $sort]) {
            DB::table('procurement_types')->where('code', $code)->update(['name' => $name, 'sort_order' => $sort]);
        }
    }

    public function down(): void
    {
        foreach (self::TYPES as $code => [, , $name, $sort]) {
            DB::table('procurement_types')->where('code', $code)->update(['name' => $name, 'sort_order' => $sort]);
        }
    }
};
