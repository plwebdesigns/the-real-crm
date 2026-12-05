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
        Schema::create('lead_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_filename');
            $table->string('stored_path');
            $table->string('delimiter', 8)->nullable();
            $table->string('status')->default('draft');
            $table->string('duplicate_mode')->default('skip');
            $table->string('assignment_mode')->default('column');
            $table->boolean('notify_agents')->default(false);
            $table->boolean('enroll_action_plans')->default(false);
            $table->foreignId('default_lead_status_id')->nullable()->constrained('lead_statuses')->nullOnDelete();
            $table->foreignId('default_lead_source_id')->nullable()->constrained('lead_sources')->nullOnDelete();
            $table->json('mapping')->nullable();
            $table->json('options')->nullable();
            $table->unsignedInteger('assignment_cursor')->default(0);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('next_row')->default(1);
            $table->unsignedInteger('chunks_processed')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index(['location_id', 'status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lead_imports');
    }
};
