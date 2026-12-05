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
        Schema::create('lead_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('outcome');
            $table->text('reason')->nullable();
            $table->json('warnings')->nullable();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('was_trashed')->default(false);
            $table->string('external_id')->nullable();
            $table->json('snapshot')->nullable();
            $table->text('undo_note')->nullable();
            $table->timestamps();

            $table->unique(['lead_import_id', 'row_number']);
            $table->index(['lead_import_id', 'outcome']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_import_rows');
    }
};
