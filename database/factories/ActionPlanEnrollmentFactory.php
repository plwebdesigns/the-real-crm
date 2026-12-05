<?php

namespace Database\Factories;

use App\Models\ActionPlan;
use App\Models\ActionPlanEnrollment;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActionPlanEnrollment>
 */
class ActionPlanEnrollmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lead_id' => Lead::factory(),
            'action_plan_id' => ActionPlan::factory(),
            'started_at' => now(),
            'ended_at' => null,
            'end_reason' => null,
            'active_slot' => fn (array $attributes): string => $attributes['lead_id'].':'.$attributes['action_plan_id'],
        ];
    }

    public function ended(): static
    {
        return $this->state(fn (): array => [
            'ended_at' => now(),
            'end_reason' => 'manual',
            'active_slot' => null,
        ]);
    }
}
