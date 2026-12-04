<?php

namespace Database\Factories;

use App\Models\IntakeEndpoint;
use App\Models\RoutingPool;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RoutingPool>
 */
class RoutingPoolFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'intake_endpoint_id' => IntakeEndpoint::factory(),
            'assignment_cursor' => 0,
        ];
    }
}
