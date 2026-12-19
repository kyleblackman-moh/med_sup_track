<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-08: the application's priority (CRITICAL | VITAL | ESSENTIAL),
 * set by the CMO's Office only, with who set it and when. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->string('priority', 16)->nullable();
            $table->foreignId('priority_set_by')->nullable()->constrained('users');
            $table->dateTime('priority_set_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropConstrainedForeignId('priority_set_by');
            $table->dropColumn(['priority', 'priority_set_at']);
        });
    }
};
