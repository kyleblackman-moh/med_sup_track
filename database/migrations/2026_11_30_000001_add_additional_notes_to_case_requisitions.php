<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-11-30: Additional Notes, one optional text box on every request
 * type (RequestSections 'additional_notes'). Additive: one nullable column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->string('additional_notes', 2000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->dropColumn('additional_notes');
        });
    }
};
