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
        Schema::table('sales', function (Blueprint $table): void {
            $table->date('contracted_at')->nullable()->after('expected_close_at');
        });

        Schema::create('milestone_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_default')->default(false);
            $table->string('sale_type')->nullable();
            $table->timestamps();

            $table->index(['location_id', 'is_default']);
        });

        Schema::create('milestone_template_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('milestone_template_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('anchor');
            $table->integer('offset_days');
            $table->boolean('is_required')->default(true);
            $table->timestamps();

            $table->unique(['milestone_template_id', 'slug']);
        });

        Schema::create('sale_milestones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('anchor');
            $table->integer('offset_days');
            $table->boolean('is_required')->default(true);
            $table->date('due_on')->nullable();
            $table->boolean('due_date_overridden')->default(false);
            $table->string('status')->default('open');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['sale_id', 'slug']);
            $table->index(['sale_id', 'status', 'due_on']);
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreignId('sale_milestone_id')
                ->nullable()
                ->unique()
                ->after('sale_id')
                ->constrained()
                ->cascadeOnDelete();
        });

        Schema::create('showings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->string('address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'starts_at']);
            $table->index(['lead_id', 'starts_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('showings');

        Schema::table('tasks', function (Blueprint $table): void {
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $table->dropUnique(['sale_milestone_id']);
                $table->dropForeign(['sale_milestone_id']);
                $table->dropColumn('sale_milestone_id');

                return;
            }

            $table->dropForeign(['sale_milestone_id']);
            $table->dropUnique(['sale_milestone_id']);
            $table->dropColumn('sale_milestone_id');
        });

        Schema::dropIfExists('sale_milestones');
        Schema::dropIfExists('milestone_template_steps');
        Schema::dropIfExists('milestone_templates');

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropColumn('contracted_at');
        });
    }
};
