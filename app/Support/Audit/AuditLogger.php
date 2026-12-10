<?php

namespace App\Support\Audit;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Enums\UserRole;
use App\Models\ActionPlanStep;
use App\Models\AuditLog;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadUser;
use App\Models\Location;
use App\Models\MilestoneTemplateStep;
use App\Models\PersonalAccessToken;
use App\Models\Sale;
use App\Models\SaleUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AuditLogger
{
    private int $depth = 0;

    private bool $resolvingActor = false;

    public function __construct(
        private AuditContext $context,
        private AuditRedactor $redactor,
    ) {}

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        AuditEvent $event,
        ?Model $subject = null,
        array $changes = [],
        array $metadata = [],
        ?User $actor = null,
        ?int $locationId = null,
        ?string $actorLabel = null,
        ?AuditChannel $channel = null,
        ?string $batchId = null,
    ): void {
        if ($this->context->suspended || $this->depth > 4) {
            return;
        }

        $this->depth++;

        try {
            $changes = $this->redactor->redact($changes);

            if ($changes === [] && in_array($event, [AuditEvent::Updated, AuditEvent::BulkUpdated], true)) {
                return;
            }

            $resolvedActor = $this->resolveActor($actor);
            $payload = [
                'occurred_at' => now(),
                'event' => $event->value,
                'channel' => ($channel ?? $this->resolveChannel())->value,
                'actor_user_id' => $resolvedActor?->getKey(),
                'actor_name' => $resolvedActor?->name,
                'actor_role' => $resolvedActor?->role instanceof UserRole ? $resolvedActor->role->value : null,
                'actor_label' => $actorLabel ?? $this->context->actorLabel,
                'location_id' => $locationId ?? $this->locationId($subject, $resolvedActor),
                'subject_type' => $this->subjectType($subject),
                'subject_id' => $subject?->getKey(),
                'subject_label' => $this->subjectLabel($subject),
                'token_id' => null,
                'token_name' => null,
                'batch_id' => $batchId ?? $this->context->batchId,
                'changes' => $changes === [] ? null : json_encode($changes),
                'metadata' => $metadata === [] ? null : json_encode($metadata),
                'ip_address' => $this->ipAddress(),
                'user_agent' => $this->userAgent(),
                'created_at' => now(),
            ];

            $token = $this->currentToken();

            if ($token instanceof PersonalAccessToken && $payload['channel'] === AuditChannel::Api->value) {
                $payload['token_id'] = $token->getKey();
                $payload['token_name'] = $token->name;
            }

            $this->writeAfterCommit($payload);
        } catch (Throwable $exception) {
            report($exception);
        } finally {
            $this->depth--;
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function export(
        string $type,
        int $rowCount,
        array $filters = [],
        ?Model $subject = null,
        ?int $locationId = null,
    ): void {
        $actor = auth()->user();

        $this->record(
            AuditEvent::Exported,
            $subject,
            metadata: [
                'export_type' => $type,
                'row_count' => $rowCount,
                'filters' => $filters,
            ],
            actor: $actor instanceof User ? $actor : null,
            locationId: $locationId ?? ($actor instanceof User ? $actor->location_id : null),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeAfterCommit(array $payload): void
    {
        $write = function () use ($payload): void {
            try {
                AuditLog::query()->insert($payload);
            } catch (Throwable $exception) {
                report($exception);
            }
        };

        if (DB::transactionLevel() === 0) {
            $write();

            return;
        }

        DB::afterCommit($write);
    }

    private function resolveActor(?User $actor): ?User
    {
        if ($actor instanceof User) {
            return $actor;
        }

        if ($this->context->actorLocked) {
            return $this->context->actor;
        }

        if ($this->context->actor instanceof User) {
            return $this->context->actor;
        }

        if ($this->resolvingActor) {
            return null;
        }

        $this->resolvingActor = true;

        try {
            $user = auth()->user();
        } finally {
            $this->resolvingActor = false;
        }

        return $user instanceof User ? $user : null;
    }

    private function resolveChannel(): AuditChannel
    {
        if ($this->context->channel instanceof AuditChannel) {
            return $this->context->channel;
        }

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return AuditChannel::System;
        }

        $request = request();

        if ($request->is('api/intake') || $request->is('api/intake/*')) {
            return AuditChannel::Intake;
        }

        if ($request->is('api/*')) {
            return AuditChannel::Api;
        }

        return AuditChannel::Web;
    }

    private function locationId(?Model $subject, ?User $actor): ?int
    {
        if ($subject instanceof Location) {
            return (int) $subject->getKey();
        }

        if ($subject instanceof User) {
            return $subject->location_id === null ? null : (int) $subject->location_id;
        }

        if ($subject instanceof PersonalAccessToken) {
            $owner = $subject->tokenable;

            return $owner instanceof User && $owner->location_id !== null
                ? (int) $owner->location_id
                : null;
        }

        if ($subject instanceof SaleUser) {
            $locationId = $subject->sale?->location_id;

            return $locationId === null ? null : (int) $locationId;
        }

        if ($subject instanceof LeadUser) {
            $locationId = $subject->lead?->location_id;

            return $locationId === null ? null : (int) $locationId;
        }

        if ($subject instanceof ActionPlanStep) {
            $locationId = $subject->plan?->location_id;

            return $locationId === null ? null : (int) $locationId;
        }

        if ($subject instanceof MilestoneTemplateStep) {
            $locationId = $subject->template?->location_id;

            return $locationId === null ? null : (int) $locationId;
        }

        if ($subject !== null && isset($subject->location_id) && $subject->location_id !== null) {
            return (int) $subject->location_id;
        }

        if ($actor instanceof User && $actor->location_id !== null) {
            return (int) $actor->location_id;
        }

        return null;
    }

    private function subjectType(?Model $subject): ?string
    {
        return match (true) {
            $subject instanceof Lead => 'lead',
            $subject instanceof Sale => 'sale',
            $subject instanceof SaleUser => 'sale_user',
            $subject instanceof LeadUser => 'lead_user',
            $subject instanceof User => 'user',
            $subject instanceof Location => 'location',
            $subject instanceof PersonalAccessToken => 'api_token',
            $subject instanceof IntakeEndpoint => 'intake_endpoint',
            $subject === null => null,
            default => str($subject::class)->classBasename()->snake()->toString(),
        };
    }

    private function subjectLabel(?Model $subject): ?string
    {
        if ($subject === null) {
            return null;
        }

        $label = match (true) {
            $subject instanceof Lead => trim($subject->first_name.' '.$subject->last_name),
            $subject instanceof Sale => $subject->street_address ?: 'Sale '.$subject->getKey(),
            $subject instanceof User, $subject instanceof Location => $subject->name,
            $subject instanceof PersonalAccessToken => $subject->name,
            $subject instanceof IntakeEndpoint => $subject->name,
            $subject instanceof SaleUser => trim(($subject->user?->name ?? 'Agent').' · '.($subject->sale?->street_address ?? 'Sale')),
            $subject instanceof LeadUser => $subject->user?->name,
            default => $subject->getAttribute('name') ?? $subject->getAttribute('title'),
        };

        if (! is_string($label) || trim($label) === '') {
            return null;
        }

        return substr($label, 0, 255);
    }

    private function currentToken(): ?PersonalAccessToken
    {
        foreach (['sanctum', config('auth.defaults.guard', 'web')] as $name) {
            $guard = auth()->guard($name);

            if (! $guard->hasUser()) {
                continue;
            }

            $user = $guard->user();

            if (! $user instanceof User) {
                continue;
            }

            $token = $user->currentAccessToken();

            if ($token instanceof PersonalAccessToken) {
                return $token;
            }
        }

        return null;
    }

    private function ipAddress(): ?string
    {
        if (DemoPrivacy::enabled() || (app()->runningInConsole() && ! app()->runningUnitTests())) {
            return null;
        }

        $ip = request()->ip();

        return is_string($ip) ? substr($ip, 0, 45) : null;
    }

    private function userAgent(): ?string
    {
        if (DemoPrivacy::enabled() || (app()->runningInConsole() && ! app()->runningUnitTests())) {
            return null;
        }

        $agent = request()->userAgent();

        return is_string($agent) ? substr($agent, 0, 512) : null;
    }
}
