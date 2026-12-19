<?php

use App\Enums\ProcurementCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-16, data only: under Ad Hoc, Emergency and Tender Unable to Supply are ticked on one line and
 * Not Awarded, Price Variation or Other Variation is chosen on the next. So Not Awarded combines with what is
 * ticked, and a variation can be chosen with nothing ticked. Four types, listed right after Not Awarded, with
 * the same documents as it (copied, not shared). ProcurementTypeSeeder lists them too.
 *
 * down() removes each one no case uses.
 */
return new class extends Migration
{
    private const TYPES = [
        'AD_HOC_EMERGENCY_NOT_AWARDED' => 'Ad Hoc - Emergency/Not Awarded',
        'AD_HOC_UNABLE_NOT_AWARDED' => 'Ad Hoc - Tender Unable to Supply/Not Awarded',
        'AD_HOC_EMERGENCY_UNABLE_NOT_AWARDED' => 'Ad Hoc - Emergency/Tender Unable to Supply/Not Awarded',
        'AD_HOC_VARIATION' => 'Ad Hoc - Variation',
    ];

    public function up(): void
    {
        $source = DB::table('procurement_types')->where('code', 'AD_HOC_NOT_AWARDED')->first();
        if ($source === null) {
            return; // A fresh database: ProcurementTypeSeeder adds them all.
        }
        $documents = DB::table('procurement_type_documents')->where('procurement_type_id', $source->id)->orderBy('sort_order')->get();

        $place = 0;
        foreach (self::TYPES as $code => $name) {
            $place += 2;
            if (DB::table('procurement_types')->where('code', $code)->exists()) {
                continue;
            }

            $id = DB::table('procurement_types')->insertGetId([
                'code' => $code,
                'name' => $name,
                'category' => ProcurementCategory::AD_HOC->value,
                'is_active' => true,
                'sort_order' => ((int) $source->sort_order) + $place,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($documents as $document) {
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
    }

    public function down(): void
    {
        foreach (array_keys(self::TYPES) as $code) {
            $id = DB::table('procurement_types')->where('code', $code)->value('id');
            if ($id === null || DB::table('cases')->where('procurement_type_id', $id)->exists()) {
                continue;
            }

            DB::table('procurement_type_documents')->where('procurement_type_id', $id)->delete();
            DB::table('procurement_types')->where('id', $id)->delete();
        }
    }
};
