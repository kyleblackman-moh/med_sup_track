<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-11-29:
 * - a quotation's lead time is free text ("2-3 weeks", "Ex stock"), so
 *   lead_time_days becomes a string. Whole numbers saved before stay as text;
 * - each quotation says whether VAT is charged (charges_vat). New rows start
 *   without VAT; rows saved before keep the VAT they were priced with;
 * - a Tender Variation names what changes (variation_kind: PRICE or
 *   MANUFACTURER_ORIGIN, App\Enums\VariationKind).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_quotations', function (Blueprint $table) {
            $table->string('lead_time_days', 50)->nullable()->change();
            $table->boolean('charges_vat')->default(false);
        });

        // Not a delete: rows saved before were priced with VAT, so their totals stay the same.
        DB::table('case_quotations')->update(['charges_vat' => true]);

        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->string('variation_kind', 40)->nullable();
        });
    }

    /** Fails if a lead time holds text: clear those first. */
    public function down(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->dropColumn('variation_kind');
        });

        Schema::table('case_quotations', function (Blueprint $table) {
            $table->dropColumn('charges_vat');
            $table->smallInteger('lead_time_days')->nullable()->change();
        });
    }
};
