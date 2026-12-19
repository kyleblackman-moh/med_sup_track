<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-03 (Group E, additive): the CAB officer's three tick boxes on
 * each funding row (App\Workflow\FundingTicks). Null on technical rows and on
 * funding rows recorded before this change (their outcome says what was ticked).
 * case_track_events stays insert-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_track_events', function (Blueprint $table) {
            $table->boolean('funds_available')->nullable();
            $table->boolean('verified_by_accounts')->nullable();
            $table->boolean('virement_required')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_track_events', fn (Blueprint $table) => $table->dropColumn(['funds_available', 'verified_by_accounts', 'virement_required']));
    }
};
