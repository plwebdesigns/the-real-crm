<?php

namespace Database\Factories;

use App\Models\Lead;
use App\Models\Showing;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Showing>
 */
class ShowingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lead_id' => Lead::factory(),
            'sale_id' => null,
            'user_id' => function (array $attributes): int {
                $lead = Lead::query()->findOrFail($attributes['lead_id']);

                return User::factory()->create([
                    'location_id' => $lead->location_id,
                ])->id;
            },
            'starts_at' => now()->copy()->addDay()->setTime(14, 0),
            'address' => null,
            'notes' => null,
        ];
    }
}
