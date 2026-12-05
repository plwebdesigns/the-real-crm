<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LeadEmailUnsubscribeTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_signed_link_sets_email_opt_out_and_a_second_visit_keeps_it(): void
    {
        $this->travelTo('2026-12-05 12:00:00');

        $lead = Lead::factory()->create();

        $this->get($lead->unsubscribeUrl())
            ->assertOk()
            ->assertSee('You are unsubscribed');

        $this->assertSame('2026-12-05 12:00:00', $lead->fresh()->email_opt_out_at?->toDateTimeString());

        $this->travelTo('2026-12-06 12:00:00');

        $this->get($lead->unsubscribeUrl())->assertOk();

        $this->assertSame('2026-12-05 12:00:00', $lead->fresh()->email_opt_out_at?->toDateTimeString());
    }

    public function test_unsigned_unsubscribe_link_returns_403(): void
    {
        $lead = Lead::factory()->create();

        $this->get('/email/unsubscribe/'.$lead->getKey())->assertForbidden();

        $this->assertNull($lead->fresh()->email_opt_out_at);
    }

    public function test_trashed_lead_can_unsubscribe_and_stays_trashed(): void
    {
        $lead = Lead::factory()->create();
        $url = $lead->unsubscribeUrl();
        $lead->delete();

        $this->get($url)
            ->assertOk()
            ->assertSee('You are unsubscribed');

        $fresh = Lead::withTrashed()->find($lead->id);

        $this->assertNotNull($fresh?->email_opt_out_at);
        $this->assertNotNull($fresh?->deleted_at);
    }
}
