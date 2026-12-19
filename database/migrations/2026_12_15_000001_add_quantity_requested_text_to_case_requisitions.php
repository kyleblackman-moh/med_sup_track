<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-15: Qty Requested accepts text ("500 Boxes of 10"). The text is kept as
 * typed; quantity_requested keeps the number read from it (App\Support\QuantityText).
 * Existing requests have no text and show their number as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->string('quantity_requested_text', 100)->nullable()->after('quantity_requested');
        });
    }

    public function down(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->dropColumn('quantity_requested_text');
        });
    }
};
