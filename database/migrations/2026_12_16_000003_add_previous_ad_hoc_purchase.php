<?php

use App\Support\FormDocumentText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-16: an Ad Hoc Price or Other Variation names its previous Ad Hoc purchase: a link to one of the
 * vendor's earlier applications (case_requisitions.previous_case_id), an uploaded PDF (purpose
 * previous_application, optional, on the four Ad Hoc types that offer a variation), or both.
 *
 * down() removes the upload's rows while no document uses them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->ulid('previous_case_id')->nullable();
            $table->foreign('previous_case_id')->references('id')->on('cases')->noActionOnDelete();
            // SQL Server does not index a foreign key by itself.
            $table->index('previous_case_id');
        });

        foreach (DB::table('procurement_types')->whereIn('code', FormDocumentText::PREVIOUS_TYPES)->pluck('id') as $typeId) {
            $documents = fn () => DB::table('procurement_type_documents')->where('procurement_type_id', $typeId);
            if ($documents()->where('purpose', 'previous_application')->exists()) {
                continue;
            }

            $documents()->insert([
                'procurement_type_id' => $typeId,
                'purpose' => 'previous_application',
                'label' => FormDocumentText::PREVIOUS_LABEL,
                'hint' => FormDocumentText::HINTS['previous_application'],
                'is_required' => false,
                // Just before Upload Signed Documents, which stays last.
                'sort_order' => ((int) $documents()->max('sort_order')) - 5,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! DB::table('documents')->where('purpose', 'previous_application')->exists()) {
            DB::table('procurement_type_documents')->where('purpose', 'previous_application')->delete();
        }

        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->dropForeign(['previous_case_id']);
            $table->dropIndex(['previous_case_id']);
            $table->dropColumn('previous_case_id');
        });
    }
};
