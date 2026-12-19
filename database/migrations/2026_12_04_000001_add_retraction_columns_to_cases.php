<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-04 (retraction): when a retracted request was last re-submitted,
 * and how many times it has been retracted. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dateTime('resubmitted_at')->nullable();
            $table->smallInteger('retraction_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropColumn(['resubmitted_at', 'retraction_count']);
        });
    }
};
