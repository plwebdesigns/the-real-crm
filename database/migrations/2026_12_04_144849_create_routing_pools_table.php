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
        Schema::create('routing_pools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intake_endpoint_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('assignment_cursor')->default(0);
            $table->timestamps();
        });

        Schema::create('routing_pool_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('routing_pool_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['routing_pool_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('routing_pool_user');
        Schema::dropIfExists('routing_pools');
    }
};
