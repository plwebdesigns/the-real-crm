<?php

namespace Tests\Feature\Api\V1;

use App\Models\Lead;
use App\Models\Location;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TaskTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_an_agent_creates_completes_and_reopens_a_task_on_their_lead(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $lead->agents()->attach($agent);

        $created = $this->api($agent)
            ->postJson('/api/v1/leads/'.$lead->id.'/tasks', [
                'type' => 'call',
                'due_at' => now()->addDay()->toDateTimeString(),
                'notes' => 'Call them back.',
                'user_id' => User::factory()->for($office)->create()->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.assignee.id', $agent->id);

        $taskId = $created->json('data.id');

        $completed = $this->api($agent)
            ->postJson('/api/v1/tasks/'.$taskId.'/complete')
            ->assertOk();

        $this->assertNotNull($completed->json('data.completed_at'));

        $task = Task::query()->find($taskId);
        $this->assertNotNull($task->completed_at);
        $this->assertSame(1, $lead->activities()->count());

        $this->api($agent)->postJson('/api/v1/tasks/'.$taskId.'/complete')->assertOk();
        $this->assertSame(1, $lead->activities()->count());

        $this->api($agent)
            ->postJson('/api/v1/tasks/'.$taskId.'/reopen')
            ->assertOk();

        $this->assertNull($task->fresh()->completed_at);
    }

    public function test_open_filter_and_cross_office_task_are_enforced(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $lead = Lead::factory()->recycle($downtown)->create();
        $open = Task::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $manager->id,
            'completed_at' => null,
        ]);
        Task::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $manager->id,
            'completed_at' => now(),
        ]);
        $westLead = Lead::factory()->recycle($westside)->create();
        $westTask = Task::factory()->create([
            'lead_id' => $westLead->id,
            'user_id' => User::factory()->for($westside)->create()->id,
        ]);

        $this->api($manager)
            ->getJson('/api/v1/tasks?open=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $open->id);

        $this->api($manager)->getJson('/api/v1/tasks/'.$westTask->id)->assertNotFound();
    }

    public function test_an_agent_can_claim_a_queued_task_for_themselves(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $lead->agents()->attach($agent);
        $task = Task::factory()->for($lead)->create(['user_id' => $agent->id]);
        $task->forceFill(['user_id' => null, 'needs_admin_assignment' => true])->saveQuietly();

        $this->api($agent)
            ->patchJson('/api/v1/tasks/'.$task->id, ['user_id' => $agent->id])
            ->assertOk()
            ->assertJsonPath('data.assignee.id', $agent->id)
            ->assertJsonPath('data.needs_admin_assignment', false);

        $this->assertSame($agent->id, $task->fresh()->user_id);
        $this->assertFalse($task->fresh()->needs_admin_assignment);
    }
}
