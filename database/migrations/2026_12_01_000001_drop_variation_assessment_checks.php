<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-01: the assessment questions are gone; Assessment of the
 * Proposed Variation is one text box again. Drops the columns that
 * 2026_11_30_000003 added (nothing reads them). Additive history: that
 * migration stays, so a database that ran it and one that didn't end the same.
 */
return new class extends Migration
{
    private const KEYS = ['quality', 'compliance', 'approvals', 'packaging', 'supply', 'evaluation', 'other'];

    public function up(): void
    {
        $columns = array_values(array_filter(
            array_merge(...array_map(fn (string $k) => ["assess_{$k}", "assess_{$k}_note"], self::KEYS)),
            fn (string $c) => Schema::hasColumn('case_requisitions', $c),
        ));

        if ($columns !== []) {
            Schema::table('case_requisitions', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }

    public function down(): void
    {
        Schema::table('case_requisitions', function (Blueprint $table) {
            foreach (self::KEYS as $key) {
                $table->string("assess_{$key}", 3)->nullable();
                $table->string("assess_{$key}_note", 500)->nullable();
            }
        });
    }
};
