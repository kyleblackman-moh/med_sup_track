<?php

use App\Enums\ProcurementCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-14, data only: Emergency and Tender Unable to Supply are checkboxes, so a request can be
 * both. The combined type "Ad Hoc - Emergency/Tender Unable to Supply" (AD_HOC_EMERGENCY_TENDER_UNABLE),
 * listed right after Tender Unable to Supply, with the same documents as it (copied, not shared).
 * ProcurementTypeSeeder lists it too.
 *
 * down() removes it while no case uses it.
 */
return new class extends Migration
{
    private const CODE = 'AD_HOC_EMERGENCY_TENDER_UNABLE';

    public function up(): void
    {
        if (DB::table('procurement_types')->where('code', self::CODE)->exists()) {
            return;
        }

        $source = DB::table('procurement_types')->where('code', 'AD_HOC_TENDER_UNABLE')->first();
        if ($source === null) {
            return; // A fresh database: ProcurementTypeSeeder adds both.
        }

        $id = DB::table('procurement_types')->insertGetId([
            'code' => self::CODE,
            'name' => 'Ad Hoc - Emergency/Tender Unable to Supply',
            'category' => ProcurementCategory::AD_HOC->value,
            'is_active' => true,
            'sort_order' => ((int) $source->sort_order) + 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (DB::table('procurement_type_documents')->where('procurement_type_id', $source->id)->orderBy('sort_order')->get() as $document) {
            DB::table('procurement_type_documents')->insert([
                'procurement_type_id' => $id,
                'purpose' => $document->purpose,
                'label' => $document->label,
                'hint' => $document->hint,
                'is_required' => $document->is_required,
                'sort_order' => $document->sort_order,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $id = DB::table('procurement_types')->where('code', self::CODE)->value('id');
        if ($id === null || DB::table('cases')->where('procurement_type_id', $id)->exists()) {
            return;
        }

        DB::table('procurement_type_documents')->where('procurement_type_id', $id)->delete();
        DB::table('procurement_types')->where('id', $id)->delete();
    }
};
