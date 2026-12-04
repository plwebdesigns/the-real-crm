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
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('action_plan_enrollment_id')
                ->nullable()
                ->after('user_id')
                ->constrained()
                ->nullOnDelete();
            $table->foreignId('action_plan_step_id')
                ->nullable()
                ->after('action_plan_enrollment_id')
                ->constrained()
                ->nullOnDelete();
            $table->boolean('needs_admin_assignment')
                ->default(false)
                ->after('action_plan_step_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('action_plan_enrollment_id');
            $table->dropConstrainedForeignId('action_plan_step_id');
            $table->dropColumn('needs_admin_assignment');
        });
    }
};
