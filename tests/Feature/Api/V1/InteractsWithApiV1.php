<?php

namespace Tests\Feature\Api\V1;

use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;

trait InteractsWithApiV1
{
    /**
     * @param  list<string>  $abilities
     */
    protected function api(User $user, array $abilities = ['*'], ?int $pin = null): static
    {
        // Sanctum keeps the first resolved user on the guard for the rest of the
        // process. A later request in the same test has to start from a new guard
        // so the bearer token is the one that authenticates.
        $this->app['auth']->forgetGuards();

        $issued = $user->createToken('test', $abilities);
        $issued->accessToken->forceFill([
            'location_id' => $pin,
            'is_integration' => $pin !== null,
        ])->save();

        return $this->withToken($issued->plainTextToken);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function leadBody(Location $office, array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('305-555-####'),
            'type' => 'buyer',
            'lead_status_id' => LeadStatus::factory()->create()->id,
            'lead_source_id' => LeadSource::factory()->create()->id,
            'location_id' => $office->id,
        ], $overrides);
    }
}
