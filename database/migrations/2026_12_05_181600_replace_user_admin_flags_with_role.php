<?php

use App\Support\UserRoleBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Existing rows keep the access they have today: a super admin stays a
     * super admin, an office administrator becomes an office manager, and
     * everyone else becomes an agent.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('agent');
            $table->timestamp('deactivated_at')->nullable();
        });

        UserRoleBackfill::apply();

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_admin', 'is_super_admin']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * Rolling back drops `deactivated_at`, so a deactivated account is active
     * again after the rollback.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_super_admin')->default(false);
        });

        UserRoleBackfill::restoreFlags();

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'deactivated_at']);
        });
    }
};
