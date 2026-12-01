<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-11-30: the Tender Variation (Change of Manufacturer/Country of
 * Origin) layout. Additive only:
 *
 * - case_variation_rows: `kind` (APPROVED = Subsequently Approved by MoH,
 *   REQUESTED = Details of Variation Requested; every existing row is
 *   APPROVED) and the template's columns. variation_type now holds a
 *   VariationChange code; existing_detail and effective_detail stay for rows
 *   saved before today and are no longer written.
 * - case_requisitions: the supplier's reason, the assessment, NIPDEC's
 *   recommendation and the proposed conditions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_variation_rows', function (Blueprint $table) {
            $table->string('kind', 20)->default('APPROVED');
            $table->string('supplier_name', 200)->nullable();
            $table->date('correspondence_date')->nullable();
            $table->string('variation_type_other', 200)->nullable();
            $table->date('effective_date')->nullable();
            $table->string('applicable_po', 100)->nullable();
            $table->string('remarks', 255)->nullable();
        });

        // The default fills existing rows on SQL Server; set explicitly so it holds on any driver.
        DB::table('case_variation_rows')->whereNull('kind')->update(['kind' => 'APPROVED']);

        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->string('variation_reason', 2000)->nullable();
            $table->string('variation_assessment', 2000)->nullable();
            $table->string('variation_recommendation', 2000)->nullable();
            $table->string('variation_conditions', 2000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->dropColumn(['variation_reason', 'variation_assessment', 'variation_recommendation', 'variation_conditions']);
        });

        Schema::table('case_variation_rows', function (Blueprint $table) {
            $table->dropColumn(['kind', 'supplier_name', 'correspondence_date', 'variation_type_other', 'effective_date', 'applicable_po', 'remarks']);
        });
    }
};
