<?php

use App\Models\AuditLog;
use App\Models\IdempotencyKey;
use Illuminate\Support\Facades\Schedule;

Schedule::command('tasks:send-due-reminders')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

/**
 * Demo database reset at 3:00 AM Eastern (the application timezone).
 * Scheduled only when APP_ENV is staging and config('demo.nightly_reset')
 * is true. Production never lists it. Destructive commands are also
 * prohibited when the flag is off or APP_ENV is production, including a
 * manual run. See docs/deployment.md.
 */
Schedule::command('migrate:fresh --seed')
    ->dailyAt('03:00')
    ->environments(['staging'])
    ->when(fn (): bool => (bool) config('demo.nightly_reset'));

Schedule::command('model:prune', [
    '--model' => [IdempotencyKey::class, AuditLog::class],
])->daily();

$heartbeat = Schedule::command('app:heartbeat')->everyMinute();

if (filled(config('ops.forge_heartbeat_url'))) {
    $heartbeat->thenPing((string) config('ops.forge_heartbeat_url'));
}
