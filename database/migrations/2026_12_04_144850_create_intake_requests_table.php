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
        Schema::create('intake_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intake_endpoint_id')->constrained()->cascadeOnDelete();
            $table->string('external_id')->nullable();
            $table->json('payload');
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('duplicate')->default(false);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['intake_endpoint_id', 'external_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('intake_requests');
    }
};
