<?php

namespace Tests\Feature\QA\Api;

use App\Models\Lead;
use App\Models\Location;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Api\V1\InteractsWithApiV1;
use Tests\TestCase;

/** QA retest of PR 50 @ 39d3e9f: new issues. Each asserts the expected behaviour; failure = finding. */
class ApiRetestFindingsTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    /** R1: reassigning a queued (needs_admin_assignment) task through PATCH leaves the flag set. fd975ed cleared it. */
    public function test_r1_admin_assigning_a_queued_task_clears_needs_admin_assignment(): void
    {
        $office = Location::factory()->create();
        $admin = User::factory()->officeManager()->for($office)->create();
        $agent = User::factory()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $this->actingAs($admin);
        $task = Task::factory()->for($lead)->create(['user_id' => $agent->id]);
        auth()->logout();
        $task->forceFill(['user_id' => null, 'needs_admin_assignment' => true])->saveQuietly();

        $this->api($admin)->patchJson('/api/v1/tasks/'.$task->id, ['user_id' => $agent->id])->assertOk();

        $this->assertFalse($task->fresh()->needs_admin_assignment);
    }

    /** R2: /agents?q= still matches e-mail, so an agent can confirm or enumerate colleague e-mails although they are no longer returned. */
    public function test_r2_agent_cannot_search_colleagues_by_email(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        User::factory()->for($office)->create(['name' => 'Zed Colleague', 'email' => 'zed.private@example.test']);

        $this->api($agent)->getJson('/api/v1/agents?q=zed.private')->assertOk()->assertJsonPath('meta.total', 0);
    }

    /** R3: a stored idempotent response replays a lead the token's user can no longer see. */
    public function test_r3_replay_does_not_return_a_record_the_caller_lost_access_to(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $other = User::factory()->for($office)->create();
        $body = $this->leadBody($office);
        unset($body['location_id']);

        $client = $this->api($agent)->withHeader('Idempotency-Key', 's1');
        $id = $client->postJson('/api/v1/leads', $body)->assertCreated()->json('data.id');
        Lead::query()->findOrFail($id)->agents()->sync([$other->id]);
        Location::query()->whereKey($office->id)->update(['agents_see_own_leads_only' => true]);

        $client->getJson('/api/v1/leads/'.$id)->assertNotFound();
        $client->postJson('/api/v1/leads', $body)->assertNotFound();
    }
}
