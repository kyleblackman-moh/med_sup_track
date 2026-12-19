<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-14: test accounts are marked by a flag, so one the Super Admin
 * makes with any email is still deleted by Delete Test Accounts. The accounts
 * made by Create Test Accounts (the .test domain) are marked here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_test_account')->default(false);
        });

        DB::table('users')->where('email', 'like', '%@moh-test-accounts.test')->update(['is_test_account' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_test_account');
        });
    }
};
