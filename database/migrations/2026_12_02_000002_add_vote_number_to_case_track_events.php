<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-02 (additive): the CAB officer may enter the Vote # with the
 * funding status. Optional; on funding rows only. case_track_events stays
 * insert-only: a changed status is a new row with its own Vote #.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_track_events', function (Blueprint $table) {
            $table->string('vote_number', 50)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_track_events', fn (Blueprint $table) => $table->dropColumn('vote_number'));
    }
};
