<?php

namespace Tests\Feature\Api\V1;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class QueryTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_pagination_caps_per_page_and_rejects_an_unknown_sort_or_include(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        Lead::factory()->count(3)->recycle($office)->create();

        $this->api($manager)
            ->getJson('/api/v1/leads?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(2, 'data');

        $this->api($manager)
            ->getJson('/api/v1/leads?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);

        $this->api($manager)
            ->getJson('/api/v1/leads?sort=email')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sort']);

        $this->api($manager)
            ->getJson('/api/v1/leads?include=secrets')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['include']);
    }

    public function test_include_limits_activities_to_the_latest_20(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        LeadActivity::factory()->count(21)->for($lead)->for($manager)->create();

        $this->api($manager)
            ->getJson('/api/v1/leads/'.$lead->id.'?include=activities')
            ->assertOk()
            ->assertJsonCount(20, 'data.activities')
            ->assertJsonMissingPath('data.reply_token');
    }
}
