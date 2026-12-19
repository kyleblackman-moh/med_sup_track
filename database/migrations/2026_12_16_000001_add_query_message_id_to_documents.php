<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kyle, 2026-12-16: a file can be attached to any query message (the vendor's
 * reply and the Ministry's). It is an ordinary document (validated, scanned,
 * stored the same way) with the message it belongs to; null for every other
 * document. No cascade: documents and messages are never hard-deleted outside
 * the erasers, which delete documents first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->ulid('query_message_id')->nullable();
            $table->foreign('query_message_id')->references('id')->on('query_messages')->noActionOnDelete();
            // SQL Server does not index a foreign key by itself.
            $table->index('query_message_id');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['query_message_id']);
            $table->dropIndex(['query_message_id']);
            $table->dropColumn('query_message_id');
        });
    }
};
