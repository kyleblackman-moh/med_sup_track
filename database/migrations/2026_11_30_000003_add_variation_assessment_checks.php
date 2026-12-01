<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-11-30: Assessment of the Proposed Variation as seven Yes / No /
 * N/A questions (App\Submissions\VariationChecks), each with a short note.
 * Additive only; variation_assessment stays as the overall assessment.
 */
return new class extends Migration
{
    private const KEYS = ['quality', 'compliance', 'approvals', 'packaging', 'supply', 'evaluation', 'other'];

    public function up(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            foreach (self::KEYS as $key) {
                $table->string("assess_{$key}", 3)->nullable();
                $table->string("assess_{$key}_note", 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            $table->dropColumn(array_merge(...array_map(fn (string $k) => ["assess_{$k}", "assess_{$k}_note"], self::KEYS)));
        });
    }
};
