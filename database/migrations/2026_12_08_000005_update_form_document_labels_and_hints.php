<?php

use App\Support\FormDocumentText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-08: the request form's document categories: "Other
 * Supporting" becomes "Additional Documents" and every category gets its
 * description. Only the types on the request form (those listing Bids); the
 * old Pharm and Non-Pharm types keep their own wording. Updates labels and
 * hints only; down() leaves them (wording, not structure).
 */
return new class extends Migration
{
    public function up(): void
    {
        $formTypes = DB::table('procurement_type_documents')->where('purpose', 'bids')->pluck('procurement_type_id');

        foreach (FormDocumentText::HINTS as $purpose => $hint) {
            $values = ['hint' => $hint, 'updated_at' => now()];
            if ($purpose === 'other_supporting') {
                $values['label'] = FormDocumentText::ADDITIONAL_LABEL;
            }

            DB::table('procurement_type_documents')
                ->whereIn('procurement_type_id', $formTypes)
                ->where('purpose', $purpose)
                ->update($values);
        }
    }

    public function down(): void
    {
        // Wording only: nothing to undo.
    }
};
