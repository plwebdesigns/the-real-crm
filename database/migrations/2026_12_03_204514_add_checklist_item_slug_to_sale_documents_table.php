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
        Schema::table('sale_documents', function (Blueprint $table) {
            $table->string('checklist_item_slug')->nullable()->after('user_id');
            $table->index(['sale_id', 'checklist_item_slug']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_documents', function (Blueprint $table) {
            $table->dropIndex(['sale_id', 'checklist_item_slug']);
            $table->dropColumn('checklist_item_slug');
        });
    }
};
