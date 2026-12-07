<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\SavedList;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedList>
 */
class SavedListFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'location_id' => null,
            'resource' => SavedList::ResourceLeads,
            'name' => fake()->unique()->words(3, true),
            'is_shared' => false,
            'payload' => [
                'filters' => [],
                'tab' => null,
                'search' => null,
                'sort' => null,
            ],
        ];
    }

    /**
     * A list shared with one office. The office does not widen who can see the leads.
     */
    public function shared(): static
    {
        return $this->state(fn (): array => [
            'is_shared' => true,
            'location_id' => Location::factory(),
        ]);
    }
}
