<?php

namespace Tests\Feature\Api\V1;

use App\Mail\LeadMessage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ActivityTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_logging_an_activity_stores_direction_and_safe_meta_and_does_not_send_mail(): void
    {
        Mail::fake();

        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $lead->agents()->attach($agent);

        $this->api($agent)
            ->postJson('/api/v1/leads/'.$lead->id.'/activities', [
                'type' => 'note',
                'body' => 'Left a voicemail.',
                'direction' => 'in',
                'meta' => [
                    'subject' => 'Voicemail',
                    'status' => 'logged',
                    'raw' => 'secret-mime',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'note')
            ->assertJsonPath('data.direction', 'in')
            ->assertJsonPath('data.meta.subject', 'Voicemail')
            ->assertJsonPath('data.meta.status', 'logged')
            ->assertJsonMissingPath('data.meta.raw')
            ->assertJsonPath('data.user.id', $agent->id);

        $this->api($agent)
            ->postJson('/api/v1/leads/'.$lead->id.'/activities', [
                'type' => 'call',
                'body' => 'Called the lead.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.direction', 'out');

        Mail::assertNothingSent();
        Mail::assertNotQueued(LeadMessage::class);
        $this->assertNull($lead->activities()->first()->meta['raw'] ?? null);
    }

    public function test_an_agent_can_list_lead_statuses_and_sources(): void
    {
        $office = Location::factory()->create(['name' => 'Downtown']);
        $agent = User::factory()->for($office)->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $source = LeadSource::factory()->create(['name' => 'Website', 'slug' => 'website']);

        $this->api($agent, ['lookups:read'])
            ->getJson('/api/v1/lead-statuses')
            ->assertOk()
            ->assertJsonFragment(['slug' => $status->slug]);

        $this->api($agent, ['lookups:read'])
            ->getJson('/api/v1/lead-sources')
            ->assertOk()
            ->assertJsonFragment(['slug' => $source->slug]);

        $this->api($agent, ['lookups:read'])
            ->getJson('/api/v1/locations')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Downtown')
            ->assertJsonPath('meta.total', 1);

        $this->api($agent, ['leads:read'])
            ->getJson('/api/v1/lead-statuses')
            ->assertForbidden();
    }
}
