<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ActionPlanTrigger;
use App\Enums\SaleType;
use App\Enums\TaskType;
use App\Models\ActionPlan;
use App\Models\ActionPlanStep;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LeadActionPlanTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_creating_a_lead_enrolls_a_matching_new_lead_plan(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $source = LeadSource::factory()->create(['name' => 'Website', 'slug' => 'website']);
        $plan = ActionPlan::factory()->create([
            'location_id' => $office->id,
            'trigger_type' => ActionPlanTrigger::NewLead,
            'trigger_lead_type' => SaleType::Buyer,
            'trigger_lead_source_id' => $source->id,
            'is_active' => true,
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'task_type' => TaskType::Call,
            'offset_minutes' => 60,
            'note_template' => 'Call {first_name} from {source}.',
        ]);

        $this->api($agent)
            ->postJson('/api/v1/leads', [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@example.com',
                'type' => 'buyer',
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
            ])
            ->assertCreated();

        $lead = Lead::query()->where('email', 'ada@example.com')->first();
        $task = $lead?->tasks()->first();

        $this->assertNotNull($lead);
        $this->assertNotNull($task);
        $this->assertTrue($lead->agents->contains($agent));
        $this->assertSame($agent->id, $task->user_id);
        $this->assertSame($plan->id, $task->actionPlanEnrollment?->action_plan_id);
        $this->assertSame('Call Ada from Website.', $task->notes);
        $this->assertFalse($task->needs_admin_assignment);
    }
}
