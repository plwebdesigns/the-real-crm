<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The first production attempt created this table, then MySQL rejected
        // the 69-character default unique-index name (the limit is 64) and did
        // not record the migration. That release never went live. The previous
        // release cannot have written a row: HonorIdempotencyKey is the only
        // insert, and IdempotencyKey pruning only deletes. Both ship in this
        // release, so the leftover table is empty and safe to drop. A fresh
        // database has no table, and dropIfExists is a no-op there.
        Schema::dropIfExists('idempotency_keys');

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('personal_access_token_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 255);
            $table->string('path', 255);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamps();

            $table->unique(
                ['personal_access_token_id', 'path', 'idempotency_key'],
                'idem_keys_token_path_key_unique',
            );
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
