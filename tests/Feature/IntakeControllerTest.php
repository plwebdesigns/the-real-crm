<?php

namespace Tests\Feature;

use App\Enums\LeadActivityType;
use App\Enums\TaskType;
use App\Jobs\ProcessIntakeLead;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\RoutingPool;
use App\Models\User;
use App\Notifications\NewLeadAssigned;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IntakeControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_401_when_credentials_are_missing(): void
    {
        [$endpoint] = $this->readyEndpoint();

        $this->postJson(route('intake.store', $endpoint), $this->payload())
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $this->assertSame(0, Lead::query()->count());
    }

    public function test_returns_401_when_the_bearer_token_is_wrong(): void
    {
        [$endpoint] = $this->readyEndpoint();

        $this->postIntake($endpoint, 'wrong-secret', $this->payload())
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $this->assertSame(0, Lead::query()->count());
    }

    public function test_returns_401_when_the_signature_does_not_match(): void
    {
        [$endpoint] = $this->readyEndpoint();

        $this->postSigned($endpoint, 'wrong-secret', $this->payload())
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $this->assertSame(0, Lead::query()->count());
    }

    public function test_returns_401_when_the_bearer_is_valid_and_the_signature_is_not(): void
    {
        [$endpoint, $secret] = $this->readyEndpoint();
        $body = json_encode($this->payload(), JSON_THROW_ON_ERROR);

        $this->call('POST', route('intake.store', $endpoint), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$secret,
            'HTTP_X_INTAKE_SIGNATURE' => hash_hmac('sha256', 'different-body', $secret),
        ], content: $body)
            ->assertUnauthorized();

        $this->assertSame(0, Lead::query()->count());
    }

    public function test_returns_404_for_an_unknown_endpoint(): void
    {
        $this->postJson('/api/intake/11111111-1111-4111-8111-111111111111', $this->payload())
            ->assertNotFound();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'missing first name' => [
                ['last_name' => 'Lovelace', 'email' => 'ada@example.com'],
                'first_name',
                'The first name field is required.',
            ],
            'missing last name' => [
                ['first_name' => 'Ada', 'email' => 'ada@example.com'],
                'last_name',
                'The last name field is required.',
            ],
            'missing email and phone' => [
                ['first_name' => 'Ada', 'last_name' => 'Lovelace'],
                'email',
                'An email or a phone number is required.',
            ],
            'invalid email' => [
                ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'not-an-email'],
                'email',
                'The email field must be a valid email address.',
            ],
            'invalid type' => [
                ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com', 'type' => 'landlord'],
                'type',
                'The selected type is invalid.',
            ],
            'bedrooms not an integer' => [
                ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com', 'bedrooms' => 'three'],
                'bedrooms',
                'The bedrooms field must be an integer.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidPayloads')]
    public function test_returns_422_for_an_invalid_payload(array $payload, string $field, string $message): void
    {
        [$endpoint, $secret] = $this->readyEndpoint();

        $this->postIntake($endpoint, $secret, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);

        $this->assertSame(0, Lead::query()->count());
    }

    public function test_returns_429_when_the_endpoint_is_throttled(): void
    {
        Queue::fake();
        RateLimiter::for('intake', fn (Request $request): Limit => Limit::perMinute(1)->by('intake-test'));

        [$endpoint, $secret] = $this->readyEndpoint();

        $this->postIntake($endpoint, $secret, $this->payload())
            ->assertAccepted();

        $this->postIntake($endpoint, $secret, $this->payload(['email' => 'second@example.com']))
            ->assertTooManyRequests();

        Queue::assertPushed(ProcessIntakeLead::class, 1);
    }

    public function test_accepts_a_bearer_token_without_a_session_and_assigns_the_lead(): void
    {
        $this->travelTo('2026-12-04 15:00:00');
        Notification::fake();

        [$endpoint, $secret, $agent, $source] = $this->readyEndpoint();
        $otherOffice = Location::factory()->create();

        $response = $this->postIntake($endpoint, $secret, $this->payload([
            'message' => 'Looking downtown.',
            'external_id' => 'vendor-42',
            'type' => 'buyer',
            'location' => 'Brickell',
            'property_type' => 'Condo',
            'price_range' => '$500k-$750k',
            'bedrooms' => 3,
            'bathrooms' => 2.5,
            'garage' => true,
            'pool' => false,
            'location_id' => $otherOffice->id,
            'notes' => 'Ignore this note.',
        ]));

        $lead = Lead::query()->firstOrFail();

        $response->assertAccepted();
        $body = $response->json();
        $this->assertSame($lead->id, $body['lead_id']);
        $this->assertFalse($body['duplicate']);
        $this->assertSame($endpoint->location_id, $lead->location_id);
        $this->assertSame($source->id, $lead->lead_source_id);
        $this->assertSame('new', $lead->status->slug);
        $this->assertSame('vendor-42', $lead->external_id);
        $this->assertSame('Brickell', $lead->location);
        $this->assertSame('Condo', $lead->property_type);
        $this->assertSame(3, $lead->bedrooms);
        $this->assertSame('2.5', $lead->bathrooms);
        $this->assertTrue($lead->garage);
        $this->assertFalse($lead->pool);
        $this->assertNull($lead->notes);
        $this->assertSame('2026-12-04 15:00:00', $lead->assigned_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($lead->agents->contains($agent));
        $this->assertSame('2026-12-04 15:00:00', $agent->fresh()->last_assigned_at?->format('Y-m-d H:i:s'));

        $activity = $lead->activities()->first();
        $this->assertNotNull($activity);
        $this->assertSame(LeadActivityType::Note, $activity->type);
        $this->assertSame("Inquiry received via Website\n\nLooking downtown.", $activity->body);
        $this->assertNull($activity->user_id);

        $task = $lead->tasks()->first();
        $this->assertNotNull($task);
        $this->assertSame(TaskType::Call, $task->type);
        $this->assertSame('Call new lead', $task->notes);
        $this->assertSame($agent->id, $task->user_id);
        $this->assertSame('2026-12-04 15:05:00', $task->due_at->format('Y-m-d H:i:s'));

        Notification::assertSentTo($agent, NewLeadAssigned::class, function (NewLeadAssigned $notification, array $channels) use ($agent): bool {
            $this->assertSame(['database'], $channels);

            return $notification->toDatabase($agent)['title'] === 'New lead assigned: Ada Lovelace';
        });
    }

    public function test_emails_the_assignee_when_they_opted_in_and_escapes_the_lead_name(): void
    {
        Notification::fake();

        [$endpoint, $secret, $agent] = $this->readyEndpoint();
        $agent->forceFill(['receives_task_reminder_emails' => true])->save();

        $this->postIntake($endpoint, $secret, $this->payload([
            'last_name' => "<script>alert('xss')</script>",
            'message' => "<script>alert('xss')</script>",
        ]))->assertAccepted();

        Notification::assertSentTo($agent, NewLeadAssigned::class, function (NewLeadAssigned $notification) use ($agent): bool {
            $html = (string) $notification->toMail($agent)->render();

            $this->assertSame(['database', 'mail'], $notification->via($agent));
            $this->assertStringContainsString('&lt;script&gt;', $html);
            $this->assertStringNotContainsString("<script>alert('xss')</script>", $html);

            return true;
        });
    }

    public function test_stores_the_in_app_notification_for_the_assignee(): void
    {
        $this->travelTo('2026-12-04 15:00:00');

        [$endpoint, $secret, $agent] = $this->readyEndpoint();

        $this->postIntake($endpoint, $secret, $this->payload())->assertAccepted();

        $lead = Lead::query()->firstOrFail();
        $notification = $agent->notifications()->first();

        $this->assertNotNull($notification);
        $this->assertSame('New lead assigned: Ada Lovelace', $notification->data['title']);
        $this->assertSame('View lead', $notification->data['actions'][0]['label']);
        $this->assertStringEndsWith('/leads/'.$lead->id.'/edit', $notification->data['actions'][0]['url']);
    }

    public function test_accepts_an_hmac_signature_without_a_bearer_token(): void
    {
        [$endpoint, $secret, $agent] = $this->readyEndpoint();

        $this->postSigned($endpoint, $secret, $this->payload(['phone' => '305-555-0199']))
            ->assertAccepted();

        $lead = Lead::query()->firstOrFail();

        $this->assertSame('3055550199', $lead->phone_digits);
        $this->assertTrue($lead->agents->contains($agent));
    }

    public function test_accepts_a_phone_number_without_an_email(): void
    {
        [$endpoint, $secret] = $this->readyEndpoint();

        $this->postIntake($endpoint, $secret, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'phone' => '(305) 555-0100',
        ])->assertAccepted();

        $lead = Lead::query()->firstOrFail();

        $this->assertNull($lead->email);
        $this->assertSame('3055550100', $lead->phone_digits);
    }

    public function test_queues_processing_and_returns_202_before_the_lead_exists(): void
    {
        Queue::fake();

        [$endpoint, $secret] = $this->readyEndpoint();

        $response = $this->postIntake($endpoint, $secret, $this->payload(['external_id' => 'vendor-7']));
        $body = $response->json();

        $response->assertAccepted();
        $this->assertNull($body['lead_id']);
        $this->assertFalse($body['duplicate']);
        $this->assertSame(0, Lead::query()->count());
        Queue::assertPushed(ProcessIntakeLead::class, 1);
    }

    public function test_replay_of_the_same_external_id_returns_the_original_lead(): void
    {
        [$endpoint, $secret] = $this->readyEndpoint();
        $payload = $this->payload(['external_id' => 'vendor-7', 'message' => 'First note.']);

        $this->postIntake($endpoint, $secret, $payload)->assertAccepted();
        $lead = Lead::query()->firstOrFail();

        $response = $this->postIntake($endpoint, $secret, $payload);
        $body = $response->json();

        $response->assertAccepted();
        $this->assertSame($lead->id, $body['lead_id']);
        $this->assertFalse($body['duplicate']);
        $this->assertSame(1, Lead::query()->count());
        $this->assertSame(1, $lead->activities()->count());
        $this->assertSame(1, $lead->tasks()->count());
    }

    public function test_returns_401_after_the_secret_is_rotated(): void
    {
        [$endpoint, $secret] = $this->readyEndpoint();
        $rotated = $endpoint->rotateSecret();

        $this->postIntake($endpoint, $secret, $this->payload())->assertUnauthorized();
        $this->postSigned($endpoint, $secret, $this->payload())->assertUnauthorized();

        $this->postIntake($endpoint->fresh(), $rotated, $this->payload())->assertAccepted();
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_same_email_in_the_office_is_a_duplicate(): void
    {
        Notification::fake();

        [$endpoint, $secret, $agent] = $this->readyEndpoint();
        $existing = Lead::factory()->recycle([$agent->location, $endpoint->source])->create([
            'email' => 'Ada@Example.com',
            'phone' => '999-555-0100',
        ]);
        $existing->agents()->attach($agent->id);

        $response = $this->postIntake($endpoint, $secret, $this->payload([
            'email' => 'ada@example.com',
            'external_id' => 'vendor-99',
            'message' => 'Calling again.',
        ]));
        $body = $response->json();

        $response->assertAccepted();
        $this->assertTrue($body['duplicate']);
        $this->assertSame($existing->id, $body['lead_id']);
        $this->assertSame(1, Lead::query()->count());
        $this->assertNull($existing->fresh()->external_id);
        $this->assertSame(1, $existing->activities()->count());
        $this->assertSame("Repeat inquiry via Website\n\nCalling again.", $existing->activities()->first()?->body);
        $this->assertSame(1, $existing->tasks()->count());
        $this->assertSame('Follow up on a repeat inquiry', $existing->tasks()->first()?->notes);
        $this->assertSame($agent->id, $existing->tasks()->first()?->user_id);
    }

    public function test_same_phone_digits_in_the_office_are_a_duplicate(): void
    {
        [$endpoint, $secret] = $this->readyEndpoint();
        $existing = Lead::factory()->recycle($endpoint->office)->create([
            'email' => 'someone-else@example.com',
            'phone' => '305-555-0100',
        ]);

        $response = $this->postIntake($endpoint, $secret, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'phone' => '(305) 555-0100',
            'external_id' => 'vendor-phone',
        ]);

        $response->assertAccepted();
        $this->assertTrue($response->json('duplicate'));
        $this->assertSame($existing->id, $response->json('lead_id'));
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_the_same_email_in_another_office_creates_a_new_lead(): void
    {
        [$endpoint, $secret] = $this->readyEndpoint();
        Lead::factory()->create([
            'email' => 'ada@example.com',
        ]);

        $this->postIntake($endpoint, $secret, $this->payload())
            ->assertAccepted()
            ->assertJsonPath('duplicate', false);

        $this->assertSame(2, Lead::query()->count());
    }

    public function test_a_paused_agent_is_skipped(): void
    {
        [$endpoint, $secret, $paused] = $this->readyEndpoint();
        $active = User::factory()->for($paused->location)->create();
        $paused->forceFill(['routing_paused' => true])->save();
        $endpoint->routingPool->agents()->sync([$paused->id, $active->id]);

        $this->postIntake($endpoint, $secret, $this->payload())->assertAccepted();

        $lead = Lead::query()->firstOrFail();

        $this->assertTrue($lead->agents->contains($active));
        $this->assertFalse($lead->agents->contains($paused));
    }

    public function test_an_empty_pool_leaves_the_lead_unassigned_and_notifies_office_admins(): void
    {
        Notification::fake();

        [$endpoint, $secret, $agent] = $this->readyEndpoint();
        $admin = User::factory()->admin()->for($agent->location)->create();
        $endpoint->routingPool->agents()->sync([]);

        $response = $this->postIntake($endpoint, $secret, $this->payload());
        $lead = Lead::query()->firstOrFail();

        $response->assertAccepted();
        $this->assertFalse($response->json('duplicate'));
        $this->assertNull($lead->assigned_at);
        $this->assertSame(0, $lead->agents()->count());
        $this->assertSame(0, $lead->tasks()->count());
        $this->assertSame(1, $lead->activities()->count());
        Notification::assertSentTo($admin, NewLeadAssigned::class, function (NewLeadAssigned $notification) use ($admin): bool {
            $this->assertSame(['database'], $notification->via($admin));

            return str_starts_with($notification->toDatabase($admin)['title'], 'New lead needs an agent:');
        });
        Notification::assertNotSentTo($agent, NewLeadAssigned::class);
    }

    public function test_an_unassigned_lead_notifies_office_managers_and_skips_other_roles(): void
    {
        Notification::fake();

        [$endpoint, $secret, $agent] = $this->readyEndpoint();
        $manager = User::factory()->officeManager()->for($agent->location)->create();
        $deactivatedManager = User::factory()->officeManager()->for($agent->location)->deactivated()->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $endpoint->routingPool->agents()->sync([$agent->id, $manager->id]);
        $agent->deactivate();

        $this->postIntake($endpoint, $secret, $this->payload())->assertAccepted();

        $lead = Lead::query()->firstOrFail();

        $this->assertNull($lead->assigned_at);
        $this->assertSame(0, $lead->agents()->count());
        Notification::assertSentTo($manager, NewLeadAssigned::class);
        Notification::assertNotSentTo($deactivatedManager, NewLeadAssigned::class);
        Notification::assertNotSentTo($broker, NewLeadAssigned::class);
        Notification::assertNotSentTo($superAdmin, NewLeadAssigned::class);
        Notification::assertNotSentTo($agent, NewLeadAssigned::class);
    }

    public function test_a_repeat_of_a_trashed_lead_does_not_create_or_restore_it(): void
    {
        Notification::fake();

        [$endpoint, $secret, $agent] = $this->readyEndpoint();
        $manager = User::factory()->officeManager()->for($agent->location)->create();
        $existing = Lead::factory()->recycle($endpoint->office)->create([
            'email' => 'ada@example.com',
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);
        $existing->agents()->attach($agent);
        $existing->delete();

        $this->postIntake($endpoint, $secret, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'message' => 'Calling again.',
        ])->assertAccepted()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('lead_id', $existing->id);

        $this->assertSame(0, Lead::query()->count());
        $this->assertSame(1, Lead::withTrashed()->count());
        $this->assertNotNull(Lead::withTrashed()->find($existing->id)?->deleted_at);
        $this->assertSame(0, $existing->tasks()->count());
        $this->assertSame(
            "Repeat inquiry via Website\n\nCalling again.",
            $existing->activities()->first()?->body,
        );
        Notification::assertSentTo($manager, NewLeadAssigned::class, function (NewLeadAssigned $notification) use ($manager): bool {
            return str_starts_with($notification->toDatabase($manager)['title'], 'Deleted lead sent another inquiry:');
        });
        Notification::assertNotSentTo($agent, NewLeadAssigned::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
        ], $overrides);
    }

    /**
     * @return array{0: IntakeEndpoint, 1: string, 2: User, 3: LeadSource}
     */
    private function readyEndpoint(): array
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $secret = 'intake-secret';
        $source = LeadSource::factory()->create([
            'name' => 'Website',
            'slug' => 'website',
        ]);
        LeadStatus::factory()->create([
            'name' => 'New',
            'slug' => 'new',
        ]);
        $endpoint = IntakeEndpoint::factory()->withSecret($secret)->create([
            'location_id' => $location->id,
            'lead_source_id' => $source->id,
            'name' => 'Website form',
        ]);
        $pool = RoutingPool::factory()->create([
            'intake_endpoint_id' => $endpoint->id,
        ]);
        $pool->agents()->sync([$agent->id]);

        return [$endpoint, $secret, $agent, $source];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postIntake(IntakeEndpoint $endpoint, string $secret, array $payload): TestResponse
    {
        return $this->postJson(route('intake.store', $endpoint), $payload, [
            'Authorization' => 'Bearer '.$secret,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSigned(IntakeEndpoint $endpoint, string $secret, array $payload): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', route('intake.store', $endpoint), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_INTAKE_SIGNATURE' => hash_hmac('sha256', $body, $secret),
        ], content: $body);
    }
}
