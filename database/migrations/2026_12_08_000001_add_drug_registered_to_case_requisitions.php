<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-08: "Is the drug registered?" (a checkbox on the form's Item
 * section). Null until the vendor saves the form with it. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->boolean('drug_registered')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->dropColumn('drug_registered');
        });
    }
};
