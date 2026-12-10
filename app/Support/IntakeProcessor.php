<?php

namespace App\Support;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Enums\LeadActivityType;
use App\Enums\SaleType;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\IntakeEndpoint;
use App\Models\IntakeRequest;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\User;
use App\Notifications\NewLeadAssigned;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class IntakeProcessor
{
    public function __construct(private LeadRouter $router) {}

    public function process(IntakeRequest $intakeRequest): void
    {
        $audit = app(AuditContext::class);

        try {
            DB::transaction(function () use ($intakeRequest, $audit): void {
                $request = IntakeRequest::query()
                    ->whereKey($intakeRequest->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($request->processed_at !== null) {
                    return;
                }

                $endpoint = $request->endpoint()->firstOrFail();
                $payload = $request->payload;
                $audit->channel = AuditChannel::Intake;
                $audit->actorLocked = true;
                $audit->actor = null;
                $audit->actorLabel = 'Intake: '.$endpoint->name;

                if (is_string($request->external_id) && $request->external_id !== '') {
                    $existing = Lead::query()
                        ->withTrashed()
                        ->where('intake_endpoint_id', $endpoint->id)
                        ->where('external_id', $request->external_id)
                        ->first();

                    if ($existing instanceof Lead) {
                        if ($existing->trashed()) {
                            $this->recordRepeat($existing, $endpoint, $payload);
                            $this->recordDuplicate($existing, $endpoint);
                            $this->finish($request, $existing, duplicate: true);

                            return;
                        }

                        $this->recordDuplicate($existing, $endpoint);
                        $this->finish($request, $existing, duplicate: false);

                        return;
                    }
                }

                $duplicate = $this->findDuplicate($endpoint, $payload);

                if ($duplicate instanceof Lead) {
                    $this->recordRepeat($duplicate, $endpoint, $payload);
                    $this->recordDuplicate($duplicate, $endpoint);
                    $this->finish($request, $duplicate, duplicate: true);

                    return;
                }

                $lead = $this->createLead($endpoint, $request, $payload);
                $this->recordInquiry($lead, $endpoint, $payload);
                $agent = $this->router->claim($endpoint);

                if ($agent instanceof User) {
                    $lead->agents()->attach($agent->id);
                    $lead->forceFill([
                        'assigned_at' => $agent->last_assigned_at,
                    ])->save();
                    $this->createCallTask($lead, $agent, 'Call new lead');
                    $agent->notify((new NewLeadAssigned($lead))->afterCommit());
                } else {
                    $this->notifyOfficeAdmins($endpoint, $lead);
                }

                $this->finish($request, $lead, duplicate: false);
            });
        } finally {
            $audit->channel = null;
            $audit->actorLocked = false;
            $audit->actor = null;
            $audit->actorLabel = null;
        }
    }

    private function recordDuplicate(Lead $lead, IntakeEndpoint $endpoint): void
    {
        app(AuditLogger::class)->record(AuditEvent::DuplicateMatched, $lead, [], [
            'endpoint' => $endpoint->name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function findDuplicate(IntakeEndpoint $endpoint, array $payload): ?Lead
    {
        return Lead::findDuplicateInOffice(
            (int) $endpoint->location_id,
            is_string($payload['email'] ?? null) ? $payload['email'] : null,
            is_string($payload['phone'] ?? null) ? $payload['phone'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createLead(IntakeEndpoint $endpoint, IntakeRequest $request, array $payload): Lead
    {
        $leadStatusId = LeadStatus::query()->where('slug', 'new')->value('id');

        if ($leadStatusId === null) {
            throw new RuntimeException('The New lead status is missing.');
        }

        $lead = new Lead;
        $lead->fill([
            'first_name' => $payload['first_name'],
            'last_name' => $payload['last_name'],
            'email' => $payload['email'] ?? null,
            'phone' => $payload['phone'] ?? null,
            'type' => $this->saleType($payload),
            'lead_status_id' => $leadStatusId,
            'lead_source_id' => $endpoint->lead_source_id,
            'location_id' => $endpoint->location_id,
            'location' => $payload['location'] ?? null,
            'property_type' => $payload['property_type'] ?? null,
            'price_range' => $payload['price_range'] ?? null,
            'bedrooms' => $payload['bedrooms'] ?? null,
            'bathrooms' => $payload['bathrooms'] ?? null,
            'garage' => array_key_exists('garage', $payload) ? $payload['garage'] : null,
            'pool' => array_key_exists('pool', $payload) ? $payload['pool'] : null,
        ]);
        $lead->forceFill([
            'external_id' => $request->external_id,
            'intake_endpoint_id' => $endpoint->id,
        ]);
        $lead->save();

        return $lead;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordInquiry(Lead $lead, IntakeEndpoint $endpoint, array $payload): void
    {
        $sourceName = (string) $endpoint->source()->value('name');

        $lead->activities()->create([
            'user_id' => null,
            'type' => LeadActivityType::Note,
            'body' => $this->inquiryBody("Inquiry received via {$sourceName}", $payload['message'] ?? null),
            'happened_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordRepeat(Lead $lead, IntakeEndpoint $endpoint, array $payload): void
    {
        $sourceName = (string) $endpoint->source()->value('name');

        $lead->activities()->create([
            'user_id' => null,
            'type' => LeadActivityType::Note,
            'body' => $this->inquiryBody("Repeat inquiry via {$sourceName}", $payload['message'] ?? null),
            'happened_at' => now(),
        ]);

        if ($lead->trashed()) {
            $this->notifyOfficeAdmins($endpoint, $lead, repeat: true, trashed: true);

            return;
        }

        $agent = $lead->agents()->orderBy('users.id')->first();

        if ($agent instanceof User) {
            $this->createCallTask($lead, $agent, 'Follow up on a repeat inquiry');
            $agent->notify((new NewLeadAssigned($lead, repeat: true))->afterCommit());

            return;
        }

        $this->notifyOfficeAdmins($endpoint, $lead, repeat: true);
    }

    private function createCallTask(Lead $lead, User $agent, string $notes): void
    {
        $lead->tasks()->create([
            'user_id' => $agent->id,
            'type' => TaskType::Call,
            'due_at' => now()->addMinutes(5),
            'notes' => $notes,
        ]);
    }

    private function notifyOfficeAdmins(IntakeEndpoint $endpoint, Lead $lead, bool $repeat = false, bool $trashed = false): void
    {
        $admins = User::query()
            ->where('location_id', $endpoint->location_id)
            ->where('role', UserRole::OfficeManager)
            ->whereNull('deactivated_at')
            ->orderBy('id')
            ->get();

        foreach ($admins as $admin) {
            $admin->notify((new NewLeadAssigned($lead, unassigned: true, repeat: $repeat, trashed: $trashed))->afterCommit());
        }
    }

    private function finish(IntakeRequest $request, Lead $lead, bool $duplicate): void
    {
        $request->forceFill([
            'lead_id' => $lead->id,
            'duplicate' => $duplicate,
            'processed_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saleType(array $payload): SaleType
    {
        $type = $payload['type'] ?? null;

        if (is_string($type)) {
            return SaleType::tryFrom($type) ?? SaleType::Buyer;
        }

        return SaleType::Buyer;
    }

    private function inquiryBody(string $summary, mixed $message): string
    {
        $message = is_string($message) ? trim($message) : '';

        if ($message === '') {
            return $summary;
        }

        return $summary."\n\n".$message;
    }
}
