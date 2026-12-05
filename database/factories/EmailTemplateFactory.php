<?php

namespace Database\Factories;

use App\Models\EmailTemplate;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailTemplate>
 */
class EmailTemplateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'name' => fake()->unique()->words(3, true),
            'subject' => 'Hello {first_name}',
            'body' => "Hi {first_name},\n\nThis is {agent_name} about {property_location}.",
        ];
    }
}
