<?php

namespace Database\Factories;

use App\Models\IntakeEndpoint;
use App\Models\LeadSource;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<IntakeEndpoint>
 */
class IntakeEndpointFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $secret = IntakeEndpoint::generateSecret();

        return [
            'location_id' => Location::factory(),
            'lead_source_id' => LeadSource::factory(),
            'name' => 'Website form',
            'public_id' => (string) Str::uuid(),
            'secret_hash' => IntakeEndpoint::hashSecret($secret),
            'signing_key' => $secret,
        ];
    }

    /**
     * Store a known secret so a test can sign requests with it.
     */
    public function withSecret(string $secret): static
    {
        return $this->state(fn (): array => [
            'secret_hash' => IntakeEndpoint::hashSecret($secret),
            'signing_key' => $secret,
        ]);
    }
}
