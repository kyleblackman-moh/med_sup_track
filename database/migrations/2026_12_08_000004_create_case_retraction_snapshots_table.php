<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-08: when a vendor retracts, the application exactly as it was
 * submitted is kept: the request form (summary, JSON) and the request letter
 * PDF (on the documents disk). Insert-only, never deleted. Linked to the
 * retraction's transition row so History can offer the copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('case_retraction_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('case_id')->constrained('cases');
            $table->foreignId('transition_id')->nullable()->constrained('case_transitions');
            $table->smallInteger('retraction_number');
            $table->string('reference_no', 40)->nullable();
            $table->string('from_status', 32);
            $table->longText('summary');
            $table->string('pdf_key', 255)->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->dateTime('created_at');
            $table->index(['case_id', 'retraction_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_retraction_snapshots');
    }
};
