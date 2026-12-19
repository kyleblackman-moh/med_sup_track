<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-11: an optional Remarks line on an order row (Orders Placed
 * with Awarded Suppliers), as the quotations have.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_purchase_orders', function (Blueprint $table) {
            $table->string('remarks', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_purchase_orders', function (Blueprint $table) {
            $table->dropColumn('remarks');
        });
    }
};
