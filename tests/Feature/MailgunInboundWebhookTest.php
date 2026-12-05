<?php

namespace Tests\Feature;

use App\Enums\LeadActivityDirection;
use App\Enums\LeadActivityType;
use App\Enums\TaskType;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Location;
use App\Models\Task;
use App\Models\User;
use App\Notifications\LeadReplied;
use App\Support\FreeText;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MailgunInboundWebhookTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_valid_signature_logs_the_reply_on_the_lead(): void
    {
        Notification::fake();

        $lead = $this->leadWithToken('abc123abc123abc123abc123');
        $agent = User::factory()->for($lead->office)->create();
        $lead->agents()->attach($agent);
        Task::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $agent->id,
            'type' => TaskType::Email,
            'notes' => 'Send the intro',
        ]);

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'subject' => 'Re: Hello',
            'stripped-text' => 'Thanks, I can tour Saturday.',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-1@example.com>'],
            ]),
        ]))->assertOk();

        $activity = $lead->activities()->first();

        $this->assertNotNull($activity);
        $this->assertNull($activity->user_id);
        $this->assertSame(LeadActivityType::Email, $activity->type);
        $this->assertSame(LeadActivityDirection::In, $activity->direction);
        $this->assertSame('Thanks, I can tour Saturday.', $activity->body);
        $this->assertSame('Re: Hello', $activity->meta['subject']);
        $this->assertSame('reply-1@example.com', $activity->meta['message_id']);
        $this->assertSame('received', $activity->meta['status']);

        Notification::assertSentTo($agent, LeadReplied::class);
    }

    public function test_invalid_signature_returns_406_and_stores_nothing(): void
    {
        $lead = $this->leadWithToken('abc123abc123abc123abc123');

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'signature' => 'not-a-valid-signature',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-2@example.com>'],
            ]),
        ]))->assertStatus(406);

        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_missing_signing_key_returns_406(): void
    {
        config(['services.mailgun.webhook_signing_key' => null]);

        $this->post($this->webhookUrl(), [
            'timestamp' => (string) now()->getTimestamp(),
            'token' => 'token-without-a-key',
            'signature' => 'anything',
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-3@example.com>'],
            ]),
        ])->assertStatus(406);

        $this->assertSame(0, LeadActivity::query()->count());
    }

    public function test_stale_timestamp_returns_406(): void
    {
        $this->leadWithToken('abc123abc123abc123abc123');

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-4@example.com>'],
            ]),
        ], timestamp: now()->subHour()->getTimestamp()))->assertStatus(406);

        $this->assertSame(0, LeadActivity::query()->count());
    }

    public function test_reused_signature_token_returns_406(): void
    {
        $this->leadWithToken('abc123abc123abc123abc123');
        $token = 'replay-token-0123456789';

        $first = $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-5@example.com>'],
            ]),
        ], token: $token);

        $this->post($this->webhookUrl(), $first)->assertOk();

        $second = $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-6@example.com>'],
            ]),
        ], token: $token);

        $this->post($this->webhookUrl(), $second)->assertStatus(406);
        $this->assertSame(1, LeadActivity::query()->count());
        $this->assertSame('reply-5@example.com', LeadActivity::query()->first()?->meta['message_id']);
    }

    public function test_same_message_id_is_stored_once(): void
    {
        $this->leadWithToken('abc123abc123abc123abc123');
        $headers = json_encode([
            ['Message-Id', '<reply-7@example.com>'],
        ]);

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'stripped-text' => 'First delivery',
            'message-headers' => $headers,
        ]))->assertOk();

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'stripped-text' => 'Retry of the same message',
            'message-headers' => $headers,
        ]))->assertOk();

        $this->assertSame(1, LeadActivity::query()->count());
        $this->assertSame('First delivery', LeadActivity::query()->first()?->body);
    }

    public function test_unknown_reply_token_returns_200_and_stores_nothing(): void
    {
        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-doesnotexist1234567890@inbound.test',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-8@example.com>'],
            ]),
        ]))->assertOk();

        $this->assertSame(0, LeadActivity::query()->count());
    }

    public function test_html_is_stripped_and_the_body_is_limited_to_free_text(): void
    {
        $lead = $this->leadWithToken('abc123abc123abc123abc123');

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'stripped-text' => null,
            'body-html' => '<p>Hello <script>alert(1)</script></p>',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-9@example.com>'],
            ]),
        ]))->assertOk();

        $this->assertSame('Hello alert(1)', $lead->activities()->first()?->body);

        $lead->activities()->delete();

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'stripped-text' => str_repeat('a', FreeText::MAX_LENGTH + 50),
            'message-headers' => json_encode([
                ['Message-Id', '<reply-10@example.com>'],
            ]),
        ]))->assertOk();

        $this->assertSame(FreeText::MAX_LENGTH, strlen((string) $lead->activities()->first()?->body));
    }

    public function test_reply_to_a_trashed_lead_is_logged_without_restoring_it(): void
    {
        Notification::fake();

        $lead = $this->leadWithToken('abc123abc123abc123abc123');
        $agent = User::factory()->for($lead->office)->create();
        Task::factory()->create([
            'lead_id' => $lead->id,
            'user_id' => $agent->id,
            'type' => TaskType::Email,
        ]);
        $lead->delete();

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'stripped-text' => 'Still interested.',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-11@example.com>'],
            ]),
        ]))->assertOk();

        $fresh = Lead::withTrashed()->find($lead->id);

        $this->assertNotNull($fresh?->deleted_at);
        $this->assertSame('Still interested.', $fresh?->activities()->first()?->body);
        Notification::assertSentTo($agent, LeadReplied::class);
    }

    public function test_reply_without_an_open_email_task_does_not_notify(): void
    {
        Notification::fake();

        $this->leadWithToken('abc123abc123abc123abc123');

        $this->post($this->webhookUrl(), $this->payload([
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'message-headers' => json_encode([
                ['Message-Id', '<reply-12@example.com>'],
            ]),
        ]))->assertOk();

        Notification::assertNothingSent();
    }

    private function leadWithToken(string $token): Lead
    {
        $location = Location::factory()->create();
        $lead = Lead::factory()->recycle($location)->create([
            'email' => 'grace@example.com',
        ]);
        $lead->forceFill(['reply_token' => $token])->saveQuietly();

        return $lead->fresh() ?? $lead;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = [], ?int $timestamp = null, ?string $token = null): array
    {
        $timestamp ??= now()->getTimestamp();
        $token ??= bin2hex(random_bytes(16));

        $payload = array_replace([
            'timestamp' => (string) $timestamp,
            'token' => $token,
            'recipient' => 'lead-abc123abc123abc123abc123@inbound.test',
            'subject' => 'Re: Hello',
            'stripped-text' => 'Thanks for the note.',
            'message-headers' => json_encode([
                ['Message-Id', '<reply@example.com>'],
            ]),
        ], $overrides);

        $payload['timestamp'] = (string) $timestamp;
        $payload['token'] = $token;

        if (! array_key_exists('signature', $overrides)) {
            $payload['signature'] = hash_hmac(
                'sha256',
                $timestamp.$token,
                (string) config('services.mailgun.webhook_signing_key'),
            );
        }

        return $payload;
    }

    private function webhookUrl(): string
    {
        return route(Filament::getDefaultPanel()->generateRouteName('webhooks.mailgun.inbound'));
    }
}
