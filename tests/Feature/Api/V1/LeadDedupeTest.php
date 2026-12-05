<?php

namespace Tests\Feature\Api\V1;

use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LeadDedupeTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_reject_returns_409_and_does_not_write(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $existing = Lead::factory()->recycle($office)->create([
            'email' => 'ada@example.com',
            'first_name' => 'Existing',
        ]);

        $this->api($manager)
            ->postJson('/api/v1/leads', $this->leadBody($office, [
                'email' => 'Ada@Example.com',
                'first_name' => 'New',
            ]))
            ->assertStatus(409)
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('data.id', $existing->id)
            ->assertJsonPath('data.first_name', 'Existing');

        $this->assertSame(1, Lead::query()->count());
    }

    public function test_skip_returns_200_and_does_not_write(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $existing = Lead::factory()->recycle($office)->create(['email' => 'ada@example.com', 'first_name' => 'Existing']);

        $this->api($manager)
            ->postJson('/api/v1/leads', $this->leadBody($office, [
                'email' => 'ada@example.com',
                'first_name' => 'New',
                'on_duplicate' => 'skip',
            ]))
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('data.first_name', 'Existing');

        $this->assertSame('Existing', $existing->fresh()->first_name);
    }

    public function test_update_writes_the_existing_lead(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $existing = Lead::factory()->recycle($office)->create(['email' => 'ada@example.com', 'first_name' => 'Existing']);

        $this->api($manager)
            ->postJson('/api/v1/leads', $this->leadBody($office, [
                'email' => 'ada@example.com',
                'first_name' => 'Updated',
                'on_duplicate' => 'update',
            ]))
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('data.first_name', 'Updated');

        $this->assertSame(1, Lead::query()->count());
        $this->assertSame('Updated', $existing->fresh()->first_name);
    }

    public function test_trashed_reject_and_skip_do_not_restore_and_update_does(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        $trashed = Lead::factory()->recycle($office)->create([
            'email' => 'ada@example.com',
            'first_name' => 'Gone',
            'lead_status_id' => $status->id,
            'lead_source_id' => $source->id,
        ]);
        $trashed->delete();

        $body = [
            'first_name' => 'Back',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'type' => 'buyer',
            'lead_status_id' => $status->id,
            'lead_source_id' => $source->id,
            'location_id' => $office->id,
        ];

        $this->api($manager)->postJson('/api/v1/leads', $body)->assertStatus(409);
        $this->assertTrue($trashed->fresh()->trashed());

        $this->api($manager)->postJson('/api/v1/leads', [...$body, 'on_duplicate' => 'skip'])->assertOk();
        $this->assertTrue($trashed->fresh()->trashed());

        $this->api($manager)
            ->postJson('/api/v1/leads', [...$body, 'on_duplicate' => 'update'])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Back')
            ->assertJsonPath('data.deleted_at', null);

        $this->assertFalse($trashed->fresh()->trashed());
        $this->assertSame(1, Lead::withTrashed()->count());
    }

    public function test_the_same_email_can_exist_in_another_office(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($westside)->create();
        Lead::factory()->recycle($downtown)->create(['email' => 'ada@example.com']);

        $this->api($manager)
            ->postJson('/api/v1/leads', $this->leadBody($westside, ['email' => 'ada@example.com']))
            ->assertCreated();

        $this->assertSame(2, Lead::query()->count());
    }

    public function test_a_hidden_duplicate_returns_409_without_the_lead(): void
    {
        $office = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($office)->create();
        $teammate = User::factory()->for($office)->create();
        $existing = Lead::factory()->recycle($office)->create(['email' => 'ada@example.com']);
        $existing->agents()->attach($teammate);

        $this->api($agent)
            ->postJson('/api/v1/leads', $this->leadBody($office, [
                'email' => 'ada@example.com',
                'on_duplicate' => 'update',
            ]))
            ->assertStatus(409)
            ->assertJsonPath('duplicate', true)
            ->assertJsonMissingPath('data');

        $this->assertSame('ada@example.com', Lead::normalizeEmail($existing->fresh()->email));
        $this->assertSame(1, Lead::query()->count());
        $this->assertFalse($existing->fresh()->trashed());
    }
}
