<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\DB;

final class DestructiveCommandGuard
{
    /**
     * Prohibit migrate:fresh, migrate:refresh, migrate:reset, migrate:rollback,
     * and db:wipe when the demo flag is off or the app is in production.
     */
    public static function apply(): void
    {
        DB::prohibitDestructiveCommands(self::prohibited());
    }

    public static function prohibited(): bool
    {
        return ! config('demo.nightly_reset') || app()->isProduction();
    }
}
