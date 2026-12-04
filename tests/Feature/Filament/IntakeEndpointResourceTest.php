<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\IntakeEndpoints\IntakeEndpointResource;
use App\Filament\Resources\IntakeEndpoints\Pages\CreateIntakeEndpoint;
use App\Filament\Resources\IntakeEndpoints\Pages\EditIntakeEndpoint;
use App\Models\IntakeEndpoint;
use App\Models\LeadSource;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class IntakeEndpointResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_office_admin_can_create_an_endpoint_and_the_secret_is_shown_once(): void
    {
        $admin = User::factory()->admin()->create();
        $agent = User::factory()->for($admin->location)->create();
        $paused = User::factory()->for($admin->location)->create();
        $source = LeadSource::factory()->create([
            'name' => 'Website',
            'slug' => 'website',
        ]);
        $otherOffice = Location::factory()->create();

        $component = Livewire::actingAs($admin)
            ->test(CreateIntakeEndpoint::class)
            ->fillForm([
                'name' => 'Website form',
                'lead_source_id' => $source->id,
                'location_id' => $otherOffice->id,
                'agent_ids' => [$agent->id, $paused->id],
                'paused_agent_ids' => [$paused->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Copy the intake secret');

        $endpoint = IntakeEndpoint::query()->firstOrFail();
        $secret = $component->instance()->plainSecret;

        $this->assertIsString($secret);
        $this->assertSame($admin->location_id, $endpoint->location_id);
        $this->assertSame($source->id, $endpoint->lead_source_id);
        $this->assertSame(hash('sha256', $secret), $endpoint->secret_hash);
        $this->assertNotSame($secret, $endpoint->getRawOriginal('signing_key'));
        $this->assertTrue($endpoint->matchesBearer($secret));
        $this->assertEqualsCanonicalizing(
            [$agent->id, $paused->id],
            $endpoint->routingPool->agents()->pluck('users.id')->all(),
        );
        $this->assertTrue($paused->fresh()->routing_paused);
        $this->assertFalse($agent->fresh()->routing_paused);
        $this->assertSame($secret, session('intake_endpoint_secret.'.$endpoint->getKey()));

        Livewire::actingAs($admin)
            ->test(EditIntakeEndpoint::class, ['record' => $endpoint->getRouteKey()])
            ->assertSee($secret)
            ->assertSee($endpoint->intakeUrl());

        $this->assertNull(session('intake_endpoint_secret.'.$endpoint->getKey()));

        Livewire::actingAs($admin)
            ->test(EditIntakeEndpoint::class, ['record' => $endpoint->getRouteKey()])
            ->assertDontSee($secret);
    }

    public function test_rotating_the_secret_shows_the_new_secret_and_rejects_the_old_one(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $original = 'original-intake-secret';
        $endpoint = IntakeEndpoint::factory()->withSecret($original)->create([
            'location_id' => $location->id,
        ]);

        $component = Livewire::actingAs($admin)
            ->test(EditIntakeEndpoint::class, ['record' => $endpoint->getRouteKey()])
            ->callAction('rotateSecret')
            ->assertHasNoActionErrors();

        $rotated = $component->instance()->revealedSecret;

        $this->assertIsString($rotated);
        $this->assertNotSame($original, $rotated);
        $component->assertSee($rotated);
        $this->assertTrue($endpoint->fresh()->matchesBearer($rotated));
        $this->assertFalse($endpoint->fresh()->matchesBearer($original));

        $this->postJson(route('intake.store', $endpoint), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
        ], [
            'Authorization' => 'Bearer '.$original,
        ])->assertUnauthorized();
    }

    public function test_office_admin_can_pick_a_lead_source_without_managing_sources(): void
    {
        Gate::policy(LeadSource::class, DenyLeadSourcePolicy::class);

        $admin = User::factory()->admin()->create();
        $source = LeadSource::factory()->create([
            'name' => 'Website',
            'slug' => 'website',
        ]);

        $this->assertFalse($admin->can('viewAny', LeadSource::class));

        Livewire::actingAs($admin)
            ->test(CreateIntakeEndpoint::class)
            ->fillForm([
                'name' => 'Website form',
                'lead_source_id' => $source->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($source->id, IntakeEndpoint::query()->firstOrFail()->lead_source_id);
    }

    public function test_agent_cannot_open_the_intake_endpoint_resource(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(IntakeEndpointResource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }
}

class DenyLeadSourcePolicy
{
    public function viewAny(User $user): bool
    {
        return false;
    }

    public function view(User $user, LeadSource $leadSource): bool
    {
        return false;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, LeadSource $leadSource): bool
    {
        return false;
    }

    public function delete(User $user, LeadSource $leadSource): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
