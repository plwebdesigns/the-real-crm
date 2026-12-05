<?php

namespace Tests\Feature\Api\V1;

use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_returns_401_when_no_token_is_provided(): void
    {
        $this->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_returns_401_when_the_token_is_invalid(): void
    {
        $this->withToken('not-a-real-token')
            ->getJson('/api/v1/me')
            ->assertUnauthorized();
    }

    public function test_returns_401_when_the_token_owner_is_deactivated(): void
    {
        $user = User::factory()->deactivated()->create();

        $this->api($user)
            ->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_returns_the_signed_in_user_role_and_abilities(): void
    {
        $office = Location::factory()->create(['name' => 'Downtown']);
        $agent = User::factory()->for($office)->create();

        $this->api($agent, ['leads:read'], $office->id)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.email', $agent->email)
            ->assertJsonPath('data.role', 'agent')
            ->assertJsonPath('data.office.name', 'Downtown')
            ->assertJsonPath('data.abilities', ['leads:read'])
            ->assertJsonPath('data.location_id', $office->id)
            ->assertJsonPath('data.token.is_integration', true);
    }
}
