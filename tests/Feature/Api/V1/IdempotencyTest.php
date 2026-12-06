<?php

namespace Tests\Feature\Api\V1;

use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_the_same_key_and_body_create_one_lead(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $body = $this->leadBody($office, ['email' => 'ada@example.com']);
        $token = $manager->createToken('idem', ['*'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $first = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'lead-ada')
            ->postJson('/api/v1/leads', $body)
            ->assertCreated();

        $this->app['auth']->forgetGuards();
        $second = $this->withToken($token)
            ->withHeader('Idempotency-Key', 'lead-ada')
            ->postJson('/api/v1/leads', $body)
            ->assertCreated();

        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_the_same_key_with_a_different_body_returns_409(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $body = $this->leadBody($office, ['email' => 'ada@example.com']);
        $token = $manager->createToken('idem', ['*'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'lead-ada')
            ->postJson('/api/v1/leads', $body)
            ->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->withHeader('Idempotency-Key', 'lead-ada')
            ->postJson('/api/v1/leads', [...$body, 'first_name' => 'Grace'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'This idempotency key was already used with a different request.');

        $this->assertSame(1, Lead::query()->count());
        $this->assertSame('Ada', Lead::query()->first()->first_name);
    }
}
