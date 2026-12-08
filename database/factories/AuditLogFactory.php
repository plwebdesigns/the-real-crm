<?php

namespace Database\Factories;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    protected $model = AuditLog::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'occurred_at' => now(),
            'event' => AuditEvent::Updated,
            'channel' => AuditChannel::Web,
            'actor_name' => fake()->name(),
            'actor_role' => 'broker',
            'subject_type' => 'lead',
            'subject_label' => fake()->name(),
            'ip_address' => fake()->ipv4(),
            'user_agent' => 'PHPUnit',
        ];
    }
}
