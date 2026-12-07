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
        Schema::create('saved_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $table->string('resource', 32)->default('leads');
            $table->string('name', 100);
            $table->string('name_scope', 64);
            $table->boolean('is_shared')->default(false);
            $table->json('payload');
            $table->timestamps();

            $table->unique(['resource', 'name_scope', 'name'], 'saved_lists_scope_name_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saved_lists');
    }
};
