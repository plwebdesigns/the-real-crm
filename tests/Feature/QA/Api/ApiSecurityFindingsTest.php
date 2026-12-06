<?php

namespace Tests\Feature\QA\Api;

use App\Models\Lead;
use App\Models\Location;
use App\Models\Sale;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Api\V1\InteractsWithApiV1;
use Tests\TestCase;

/**
 * QA (PR 50): each test asserts the SECURE / expected behaviour.
 * A failing test here is a finding.
 */
class ApiSecurityFindingsTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    /** F1: include=sale exposes a sale (price, commissions) the agent cannot open via /sales/{id}. */
    public function test_f1_include_sale_does_not_expose_unassigned_sale_on_show(): void
    {
        $office = Location::factory()->create(); // shared pipeline
        $agent = User::factory()->for($office)->create();
        $teammate = User::factory()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $lead->agents()->attach($teammate);
        $sale = Sale::factory()->withoutAgents()->for($lead)->create(['location_id' => $office->id]);
        $sale->agents()->attach($teammate->id, ['commission_percent' => 100]);

        $this->api($agent)->getJson('/api/v1/sales/'.$sale->id)->assertNotFound();

        $this->api($agent)->getJson('/api/v1/leads/'.$lead->id.'?include=sale')
            ->assertOk()
            ->assertJsonMissingPath('data.sale');
    }

    public function test_f1_include_sale_does_not_expose_unassigned_sales_on_index(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $teammate = User::factory()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $lead->agents()->attach($teammate);
        $sale = Sale::factory()->withoutAgents()->for($lead)->create(['location_id' => $office->id]);
        $sale->agents()->attach($teammate->id, ['commission_percent' => 100]);

        $this->api($agent)->getJson('/api/v1/sales')->assertOk()->assertJsonPath('meta.total', 0);

        $rows = $this->api($agent)->getJson('/api/v1/leads?include=sale')->assertOk()->json('data');
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('sale', $row, 'Lead '.$row['id'].' leaked an unassigned sale');
        }
    }

    /** F2: idempotency replay runs before the ability middleware and is keyed per user, not per token. */
    public function test_f2_idempotency_replay_does_not_bypass_token_abilities(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $body = $this->leadBody($office, ['location_id' => null]);
        unset($body['location_id']);

        $this->api($agent, ['*'])
            ->withHeader('Idempotency-Key', 'order-1001')
            ->postJson('/api/v1/leads', $body)
            ->assertCreated();

        $this->api($agent, ['tasks:read'])
            ->withHeader('Idempotency-Key', 'order-1001')
            ->postJson('/api/v1/leads', $body)
            ->assertForbidden();
    }

    public function test_f2_idempotency_replay_does_not_cross_office_pins(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $broker = User::factory()->broker()->create();
        $body = $this->leadBody($downtown);

        $this->api($broker, ['*'])
            ->withHeader('Idempotency-Key', 'k-1')
            ->postJson('/api/v1/leads', $body)
            ->assertCreated();

        // A Westside-pinned token of the same owner must not receive a Downtown lead body.
        $this->api($broker, ['*'], $westside->id)
            ->withHeader('Idempotency-Key', 'k-1')
            ->postJson('/api/v1/leads', $body)
            ->assertStatus(422);
    }

    /** F3: unauthenticated request without Accept: application/json returns 500 (Route [login] not defined). */
    public function test_f3_unauthenticated_without_json_accept_is_401_not_500(): void
    {
        $this->get('/api/v1/leads')->assertUnauthorized();
        $this->get('/api/v1/me', ['Accept' => '*/*'])->assertUnauthorized();
    }

    /** F4: an agent can list every colleague's email address and role; the panel's UserPolicy::viewAny denies agents. */
    public function test_f4_agent_cannot_harvest_colleague_emails_from_agents_lookup(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $colleague = User::factory()->for($office)->create(['email' => 'private.colleague@example.test']);

        $response = $this->api($agent)->getJson('/api/v1/agents')->assertOk();
        $this->assertStringNotContainsString('private.colleague@example.test', $response->getContent());
    }

    /**
     * F5 is kept: an own-leads-only agent who matches a teammate's email or phone
     * gets 409 duplicate:true on create, and 422 when they PATCH their own lead onto that contact.
     */
    public function test_f5_duplicate_create_returns_409_and_patch_returns_422(): void
    {
        $office = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($office)->create();
        $teammate = User::factory()->for($office)->create();
        $hidden = Lead::factory()->recycle($office)->create([
            'email' => 'secret.client@example.test',
            'phone' => '305-555-0199',
        ]);
        $hidden->agents()->attach($teammate);
        $mine = Lead::factory()->recycle($office)->create([
            'email' => 'mine@example.test',
            'phone' => '305-555-0101',
        ]);
        $mine->agents()->attach($agent);

        $emailBody = $this->leadBody($office, [
            'email' => 'secret.client@example.test',
            'phone' => '305-555-0102',
        ]);
        unset($emailBody['location_id']);

        $this->api($agent)->postJson('/api/v1/leads', $emailBody)
            ->assertStatus(409)
            ->assertJsonPath('duplicate', true)
            ->assertJsonMissingPath('data');

        $phoneBody = $this->leadBody($office, [
            'email' => 'another@example.test',
            'phone' => '305-555-0199',
        ]);
        unset($phoneBody['location_id']);

        $this->api($agent)->postJson('/api/v1/leads', $phoneBody)
            ->assertStatus(409)
            ->assertJsonPath('duplicate', true)
            ->assertJsonMissingPath('data');

        $this->assertSame(2, Lead::query()->count());

        $this->api($agent)
            ->patchJson('/api/v1/leads/'.$mine->id, ['email' => 'secret.client@example.test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertSame('mine@example.test', $mine->fresh()->email);
    }

    /** F6 (functional): PATCH /tasks/{id} user_id is documented but silently ignored for admins. */
    public function test_f6_admin_can_reassign_task_via_patch(): void
    {
        $office = Location::factory()->create();
        $admin = User::factory()->officeManager()->for($office)->create();
        $a = User::factory()->for($office)->create();
        $b = User::factory()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $this->actingAs($admin);
        $task = Task::factory()->for($lead)->create(['user_id' => $a->id]);
        auth()->logout();

        $this->api($admin)->patchJson('/api/v1/tasks/'.$task->id, ['user_id' => $b->id])
            ->assertOk()
            ->assertJsonPath('data.assignee.id', $b->id);
    }

    /** F7: 403/404 bodies are {"message":""} with APP_DEBUG=false. */
    public function test_f7_error_bodies_have_a_message(): void
    {
        config(['app.debug' => false]);
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();

        $this->api($agent)->getJson('/api/v1/leads/999999')
            ->assertNotFound()
            ->assertJson(fn ($json) => $json->where('message', fn ($m) => $m !== '')->etc());
    }

    /** F8 (low): API lets an admin assign a new task to a deactivated user; the panel picker excludes them. */
    public function test_f8_task_cannot_be_assigned_to_deactivated_user(): void
    {
        $office = Location::factory()->create();
        $admin = User::factory()->officeManager()->for($office)->create();
        $gone = User::factory()->for($office)->create(['deactivated_at' => now()]);
        $lead = Lead::factory()->recycle($office)->create();

        $this->api($admin)->postJson('/api/v1/leads/'.$lead->id.'/tasks', [
            'type' => 'call', 'due_at' => now()->addDay()->toIso8601String(), 'user_id' => $gone->id,
        ])->assertStatus(422);
    }
}
