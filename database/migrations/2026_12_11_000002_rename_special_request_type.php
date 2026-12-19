<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kyle, 2026-12-11, data only: "Special Request" becomes "Special Purchase".
 * The code stays SPECIAL_REQUEST; ProcurementTypeSeeder matches.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('procurement_types')->where('code', 'SPECIAL_REQUEST')->update(['name' => 'Special Purchase']);
    }

    public function down(): void
    {
        DB::table('procurement_types')->where('code', 'SPECIAL_REQUEST')->update(['name' => 'Special Request']);
    }
};
