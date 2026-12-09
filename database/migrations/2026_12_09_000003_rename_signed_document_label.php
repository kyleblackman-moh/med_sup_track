<?php

use App\Support\FormDocumentText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-09: the request form's fifth upload reads "Upload Signed Documents" (was "Signed
 * Document"). Only rows that still have the old label (a database that ran 2026_12_09_000002 before
 * the rename); 000002 now inserts the new label itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('procurement_type_documents')
            ->where('purpose', 'signed_request')
            ->where('label', FormDocumentText::OLD_SIGNED_LABEL)
            ->update(['label' => FormDocumentText::SIGNED_LABEL, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('procurement_type_documents')
            ->where('purpose', 'signed_request')
            ->where('label', FormDocumentText::SIGNED_LABEL)
            ->update(['label' => FormDocumentText::OLD_SIGNED_LABEL, 'updated_at' => now()]);
    }
};
