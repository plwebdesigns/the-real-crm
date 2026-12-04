<?php

namespace Database\Factories;

use App\Models\IntakeEndpoint;
use App\Models\IntakeRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IntakeRequest>
 */
class IntakeRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'intake_endpoint_id' => IntakeEndpoint::factory(),
            'external_id' => fake()->uuid(),
            'payload' => [
                'first_name' => fake()->firstName(),
                'last_name' => fake()->lastName(),
                'email' => fake()->safeEmail(),
            ],
            'lead_id' => null,
            'duplicate' => false,
            'processed_at' => null,
        ];
    }
}
