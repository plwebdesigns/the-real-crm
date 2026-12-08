<?php

namespace Database\Factories;

use App\Models\SystemHeartbeat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SystemHeartbeat>
 */
class SystemHeartbeatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => SystemHeartbeat::Scheduler,
            'recorded_at' => now(),
            'status' => null,
            'meta' => null,
        ];
    }

    public function scheduler(): static
    {
        return $this->state(fn (): array => [
            'key' => SystemHeartbeat::Scheduler,
        ]);
    }

    public function queueWorker(): static
    {
        return $this->state(fn (): array => [
            'key' => SystemHeartbeat::QueueWorker,
        ]);
    }
}
