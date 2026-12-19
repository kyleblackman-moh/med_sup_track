<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;

/**
 * Kyle, 2026-12-14: no recovery codes for anyone. Every stored set is replaced
 * with an empty list (the column stays encrypted JSON, as Fortify expects), so
 * a code saved before the change can never be used. A lost phone is reset by
 * another ICT Super Admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        $empty = Fortify::currentEncrypter()->encrypt('[]');

        DB::table('users')->whereNotNull('two_factor_recovery_codes')->orderBy('id')
            ->chunkById(200, function ($users) use ($empty) {
                DB::table('users')->whereIn('id', $users->pluck('id'))->update(['two_factor_recovery_codes' => $empty]);
            });
    }

    public function down(): void
    {
        // The old codes are gone on purpose; nothing to restore.
    }
};
