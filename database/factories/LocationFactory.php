<?php

namespace Database\Factories;

use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Location>
 */
class LocationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'name' => Str::title($name),
            'agents_see_own_leads_only' => false,
        ];
    }

    /**
     * Agents in this office see only leads assigned to them.
     */
    public function agentsSeeOwnLeadsOnly(): static
    {
        return $this->state(fn (): array => [
            'agents_see_own_leads_only' => true,
        ]);
    }
}
