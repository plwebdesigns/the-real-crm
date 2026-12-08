<?php

namespace App\Support\Ops;

use App\Models\SystemHeartbeat;
use Illuminate\Support\Facades\Cache;

final class HeartbeatRecorder
{
    public const ThrottleSeconds = 30;

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function record(string $key, ?string $status = null, ?array $meta = null): void
    {
        if (! Cache::add($this->throttleKey($key), true, now()->addSeconds(self::ThrottleSeconds))) {
            return;
        }

        SystemHeartbeat::query()->updateOrCreate(
            ['key' => $key],
            [
                'recorded_at' => now(),
                'status' => $status,
                'meta' => $meta,
            ],
        );
    }

    public function recordScheduledTask(?string $command, string $status): void
    {
        if (! is_string($command)) {
            return;
        }

        if (str_contains($command, 'app:heartbeat')) {
            $this->record(SystemHeartbeat::Scheduler);

            return;
        }

        if (str_contains($command, 'tasks:send-due-reminders')) {
            $this->record(SystemHeartbeat::Reminders, $status);
        }
    }

    private function throttleKey(string $key): string
    {
        return 'ops-heartbeat:'.$key;
    }
}
