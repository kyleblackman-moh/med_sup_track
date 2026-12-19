<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-10 (Vendor, CMO, Vendor): the "No" answer to "Hardcopy
 * Received?" (the three received columns keep their own meaning), and the
 * letters and vendor queries the CMO sends now or in 24 hours. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dateTime('hardcopy_answered_no_at')->nullable();
            $table->foreignId('hardcopy_answered_no_by')->nullable()->constrained('users');
        });

        Schema::create('case_sends', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('case_id')->constrained('cases');
            $table->string('kind', 16);                        // LETTER | QUERY | REPLACEMENT
            $table->foreignUlid('document_id')->nullable()->constrained('documents');
            $table->date('letter_date')->nullable();
            $table->foreignId('route_id')->nullable()->constrained('query_routes');
            $table->string('subject', 150)->nullable();
            $table->text('body')->nullable();
            $table->dateTime('due_at');
            $table->foreignId('created_by')->constrained('users');
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->dateTime('failed_at')->nullable();
            $table->string('failure', 32)->nullable();         // a fixed code (CaseSend::FAILURES)
            $table->timestamps();

            $table->index(['case_id', 'created_at']);
            $table->index('document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_sends');

        Schema::table('cases', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hardcopy_answered_no_by');
            $table->dropColumn('hardcopy_answered_no_at');
        });
    }
};
