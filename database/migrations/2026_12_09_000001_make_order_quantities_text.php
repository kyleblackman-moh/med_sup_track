<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-09: Qty Ordered and Qty Delivered on an order (and an Approved
 * Tender Excess, the same table) are free text, for example "3,000 boxes" or
 * "Pending". The decimal columns become nvarchar(64); existing figures keep
 * their digits ("3000.00"). quantity_delivered loses its DEFAULT 0 (the change
 * drops the default constraint): an order with nothing delivered is blank or 0
 * as typed.
 *
 * Forward-only: down() does nothing. Going back to decimal would fail on any
 * row holding words, and must not be done by changing or deleting them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_purchase_orders', function (Blueprint $table) {
            $table->string('quantity_ordered', 64)->nullable()->change();
            $table->string('quantity_delivered', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Forward-only (see above).
    }
};
