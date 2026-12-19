<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-02 (additive):
 * - Country of Manufacture beside Country of Origin on the award rows and the
 *   quotation rows (the two can differ).
 * - A batch number on each stock expiry row (the row's quantity column is
 *   already there).
 * - VAT is typed per quotation as a percentage, in the existing vat_rate column
 *   (the VAT tick, charges_vat, is no longer on the form; the column stays).
 *   A request-form quotation that was ticked keeps its VAT: its vat_rate is set
 *   to the rate the tick charged (config procurement.vat_rate, as a percentage),
 *   so its totals do not change. The old Pharm / Non-Pharm rows already have
 *   their own vat_rate and are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_tender_awards', function (Blueprint $table) {
            $table->string('country_of_manufacture', 100)->nullable();
        });
        Schema::table('case_quotations', function (Blueprint $table) {
            $table->string('country_of_manufacture', 100)->nullable();
        });
        Schema::table('case_stock_expiries', function (Blueprint $table) {
            $table->string('batch_number', 64)->nullable();
        });

        $rate = bcmul((string) config('procurement.vat_rate', '0'), '100', 2);
        $oldTypes = DB::table('procurement_types')->whereIn('code', ['AD_HOC_PHARM', 'AD_HOC_NON_PHARM'])->pluck('id');

        DB::table('case_quotations')
            ->where('charges_vat', true)
            ->whereNull('vat_rate')
            ->whereIn('case_id', DB::table('cases')->select('id')->whereNotIn('procurement_type_id', $oldTypes))
            ->update(['vat_rate' => $rate]);
    }

    public function down(): void
    {
        Schema::table('case_tender_awards', fn (Blueprint $table) => $table->dropColumn('country_of_manufacture'));
        Schema::table('case_quotations', fn (Blueprint $table) => $table->dropColumn('country_of_manufacture'));
        Schema::table('case_stock_expiries', fn (Blueprint $table) => $table->dropColumn('batch_number'));
    }
};
