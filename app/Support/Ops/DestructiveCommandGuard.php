<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\DB;

final class DestructiveCommandGuard
{
    /**
     * Prohibit migrate:fresh, migrate:refresh, migrate:reset, migrate:rollback,
     * and db:wipe when the demo flag is off or any view of the environment is
     * production. Artisan's --env option only replaces app()->environment().
     * config('app.env') and the process APP_ENV stay on the real server value.
     */
    public static function apply(): void
    {
        DB::prohibitDestructiveCommands(self::prohibited());
    }

    public static function prohibited(): bool
    {
        return ! config('demo.nightly_reset') || self::isProduction();
    }

    public static function isProduction(): bool
    {
        $environments = [
            config('app.env'),
            app()->environment(),
            getenv('APP_ENV'),
            $_SERVER['APP_ENV'] ?? null,
            $_ENV['APP_ENV'] ?? null,
        ];

        foreach ($environments as $environment) {
            if (is_string($environment) && strtolower($environment) === 'production') {
                return true;
            }
        }

        return false;
    }
}
