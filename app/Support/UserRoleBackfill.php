<?php

namespace App\Support;

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;

class UserRoleBackfill
{
    /**
     * Map the retired admin flags onto `role`.
     *
     * The column is added with a default of agent, so a row with neither
     * flag stays an agent. Super admin wins when both flags are set.
     */
    public static function apply(string $table = 'users'): void
    {
        DB::table($table)->where('is_super_admin', true)->update([
            'role' => UserRole::SuperAdmin->value,
        ]);

        DB::table($table)
            ->where('is_admin', true)
            ->where('is_super_admin', false)
            ->update([
                'role' => UserRole::OfficeManager->value,
            ]);
    }

    /**
     * Restore the retired flags from `role` before that column is dropped.
     *
     * Deactivated accounts become active again. The timestamp is not stored
     * on the old columns.
     */
    public static function restoreFlags(string $table = 'users'): void
    {
        DB::table($table)->where('role', UserRole::SuperAdmin->value)->update([
            'is_admin' => true,
            'is_super_admin' => true,
        ]);

        DB::table($table)->where('role', UserRole::OfficeManager->value)->update([
            'is_admin' => true,
            'is_super_admin' => false,
        ]);
    }
}
