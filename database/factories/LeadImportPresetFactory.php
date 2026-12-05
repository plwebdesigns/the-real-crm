<?php

namespace Database\Factories;

use App\Models\LeadImportPreset;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeadImportPreset>
 */
class LeadImportPresetFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'user_id' => User::factory()->officeManager(),
            'name' => fake()->unique()->words(2, true),
            'mapping' => [
                'First Name' => 'first_name',
                'Last Name' => 'last_name',
                'Email' => 'email',
            ],
        ];
    }
}
