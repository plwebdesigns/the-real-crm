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
        Schema::table('lead_statuses', function (Blueprint $table) {
            $table->unique('name');
        });

        Schema::table('sale_statuses', function (Blueprint $table) {
            $table->unique('name');
        });

        Schema::table('lead_sources', function (Blueprint $table) {
            $table->unique('name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('lead_statuses', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });

        Schema::table('sale_statuses', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });

        Schema::table('lead_sources', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });
    }
};
