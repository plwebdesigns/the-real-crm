<?php

namespace Database\Factories;

use App\Enums\ActionPlanTrigger;
use App\Models\ActionPlan;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActionPlan>
 */
class ActionPlanFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'name' => fake()->words(3, true),
            'trigger_type' => ActionPlanTrigger::NewLead,
            'trigger_lead_status_id' => null,
            'trigger_lead_type' => null,
            'trigger_lead_source_id' => null,
            'is_active' => true,
        ];
    }

    /**
     * A plan every office can run. Only a super admin can edit it.
     */
    public function firmWide(): static
    {
        return $this->state(fn (): array => [
            'location_id' => null,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => [
            'is_active' => false,
        ]);
    }
}
