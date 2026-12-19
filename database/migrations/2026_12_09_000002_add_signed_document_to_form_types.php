<?php

use App\Support\FormDocumentText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-09: the request form gets a Signed Document upload (purpose
 * signed_request), optional, after Additional Documents. Only the types on the
 * request form (those listing Bids); the old Pharm and Non-Pharm types keep
 * their own Signed Request row. ProcurementTypeSeeder lists it too.
 *
 * down() removes the rows it added, while no document uses them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $formTypes = DB::table('procurement_type_documents')->where('purpose', 'bids')->pluck('procurement_type_id');

        foreach ($formTypes as $typeId) {
            if (DB::table('procurement_type_documents')->where('procurement_type_id', $typeId)->where('purpose', 'signed_request')->exists()) {
                continue;
            }

            DB::table('procurement_type_documents')->insert([
                'procurement_type_id' => $typeId,
                'purpose' => 'signed_request',
                'label' => FormDocumentText::SIGNED_LABEL,
                'hint' => FormDocumentText::HINTS['signed_request'],
                'is_required' => false,
                'sort_order' => ((int) DB::table('procurement_type_documents')->where('procurement_type_id', $typeId)->max('sort_order')) + 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (DB::table('documents')->where('purpose', 'signed_request')->exists()) {
            return;
        }

        $formTypes = DB::table('procurement_type_documents')->where('purpose', 'bids')->pluck('procurement_type_id');
        DB::table('procurement_type_documents')
            ->whereIn('procurement_type_id', $formTypes)
            ->where('purpose', 'signed_request')
            ->where('label', FormDocumentText::SIGNED_LABEL)
            ->delete();
    }
};
