<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_returns_429_and_retry_after_when_the_token_exceeds_the_limit(): void
    {
        config(['api.v1_per_minute' => 2]);
        $user = User::factory()->create();
        $token = $user->createToken('test', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too Many Requests.')
            ->assertHeader('Retry-After');
    }
}
