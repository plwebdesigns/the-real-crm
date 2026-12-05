<?php

namespace App\Support\Api;

use App\Enums\DuplicateLeadBehavior;
use App\Filament\Resources\Leads\Schemas\LeadForm;
use App\Models\Lead;
use App\Models\Location;
use App\Support\ActionPlanEnroller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LeadWriter
{
    public function __construct(
        private ApiRecords $records,
        private ActionPlanEnroller $enroller,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>|null  $agentIds
     */
    public function create(
        ApiContext $context,
        array $attributes,
        ?array $agentIds,
        DuplicateLeadBehavior $onDuplicate,
    ): LeadWriteResult {
        $locationId = $this->locationId($context, $attributes['location_id'] ?? null);
        unset($attributes['location_id']);
        $attributes['location_id'] = $locationId;

        $duplicate = Lead::findDuplicateInOffice(
            $locationId,
            isset($attributes['email']) ? (string) $attributes['email'] : null,
            isset($attributes['phone']) ? (string) $attributes['phone'] : null,
        );

        if ($duplicate instanceof Lead) {
            return $this->resolveDuplicate($context, $duplicate, $attributes, $agentIds, $onDuplicate);
        }

        if ($agentIds === null && $context->user->isAgent()) {
            $agentIds = [$context->user->id];
        }

        $agentIds = $this->assignableAgentIds($locationId, $agentIds ?? []);

        $lead = DB::transaction(function () use ($attributes, $agentIds): Lead {
            $lead = new Lead;
            $lead->fill($attributes);
            $lead->save();

            if ($agentIds !== []) {
                $lead->agents()->sync($agentIds);
            }

            if ($agentIds !== [] && $lead->assigned_at === null) {
                $lead->forceFill(['assigned_at' => now()])->save();
            }

            return $lead;
        });

        $this->enroller->flushNewLead($lead->fresh() ?? $lead);

        return new LeadWriteResult($lead->fresh() ?? $lead, 201, false, true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>|null  $agentIds
     */
    public function update(ApiContext $context, Lead $lead, array $attributes, ?array $agentIds): Lead
    {
        if (array_key_exists('location_id', $attributes)) {
            $submitted = $attributes['location_id'];
            unset($attributes['location_id']);

            if ($submitted !== null && (int) $submitted !== (int) $lead->location_id) {
                throw ValidationException::withMessages([
                    'location_id' => 'The office cannot be changed.',
                ]);
            }
        }

        if (! $context->user->can('update', $lead)) {
            abort(403);
        }

        $this->assertContactRemains($lead, $attributes);
        $this->assertNoOtherDuplicate($lead, $attributes);

        $lead->fill($attributes);
        $lead->save();

        if ($agentIds !== null) {
            $allowed = $this->assignableAgentIds((int) $lead->location_id, $agentIds);
            $lead->agents()->sync($allowed);

            if ($allowed !== [] && $lead->assigned_at === null) {
                $lead->forceFill(['assigned_at' => now()])->save();
            }
        }

        return $lead->fresh() ?? $lead;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>|null  $agentIds
     */
    private function resolveDuplicate(
        ApiContext $context,
        Lead $duplicate,
        array $attributes,
        ?array $agentIds,
        DuplicateLeadBehavior $onDuplicate,
    ): LeadWriteResult {
        if (! $this->records->leadIsVisible($context, $duplicate)) {
            return new LeadWriteResult(null, 409, true, false);
        }

        if ($onDuplicate === DuplicateLeadBehavior::Reject) {
            return new LeadWriteResult($duplicate, 409, true, true);
        }

        if ($onDuplicate === DuplicateLeadBehavior::Skip) {
            return new LeadWriteResult($duplicate, 200, true, true);
        }

        if ($duplicate->trashed()) {
            if (! $context->user->can('restore', $duplicate)) {
                abort(403);
            }

            $duplicate->restore();
        }

        unset($attributes['location_id']);
        $updated = $this->update($context, $duplicate, $attributes, $agentIds);

        return new LeadWriteResult($updated, 200, true, true);
    }

    private function locationId(ApiContext $context, mixed $submitted): int
    {
        $user = $context->user;

        if ($context->pinnedLocationId !== null) {
            if ($submitted !== null && (int) $submitted !== $context->pinnedLocationId) {
                throw ValidationException::withMessages([
                    'location_id' => 'The office must match the token pin.',
                ]);
            }

            if (! $user->canAccessLocation($context->pinnedLocationId)) {
                abort(403);
            }

            return $context->pinnedLocationId;
        }

        if (! $user->seesAllOffices()) {
            if ($user->location_id === null) {
                abort(403);
            }

            if ($submitted !== null && (int) $submitted !== (int) $user->location_id) {
                throw ValidationException::withMessages([
                    'location_id' => 'You can only create leads in your office.',
                ]);
            }

            return (int) $user->location_id;
        }

        if ($submitted === null || $submitted === '') {
            throw ValidationException::withMessages([
                'location_id' => 'The location id field is required.',
            ]);
        }

        if (! Location::query()->whereKey((int) $submitted)->exists()) {
            throw ValidationException::withMessages([
                'location_id' => 'The selected location id is invalid.',
            ]);
        }

        return (int) $submitted;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertContactRemains(Lead $lead, array $attributes): void
    {
        $email = array_key_exists('email', $attributes) ? $attributes['email'] : $lead->email;
        $phone = array_key_exists('phone', $attributes) ? $attributes['phone'] : $lead->phone;
        $email = is_string($email) ? trim($email) : $email;
        $phone = is_string($phone) ? trim($phone) : $phone;

        if (($email === null || $email === '') && ($phone === null || $phone === '')) {
            throw ValidationException::withMessages([
                'email' => 'An email or a phone number is required.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertNoOtherDuplicate(Lead $lead, array $attributes): void
    {
        if (! array_key_exists('email', $attributes) && ! array_key_exists('phone', $attributes)) {
            return;
        }

        $email = array_key_exists('email', $attributes) ? $attributes['email'] : $lead->email;
        $phone = array_key_exists('phone', $attributes) ? $attributes['phone'] : $lead->phone;
        $match = Lead::findDuplicateInOffice(
            (int) $lead->location_id,
            is_string($email) ? $email : null,
            is_string($phone) ? $phone : null,
        );

        if ($match instanceof Lead && $match->isNot($lead)) {
            throw ValidationException::withMessages([
                'email' => 'A lead with this email or phone already exists in this office.',
            ]);
        }
    }

    /**
     * @param  list<int>  $agentIds
     * @return list<int>
     */
    private function assignableAgentIds(int $locationId, array $agentIds): array
    {
        $agentIds = array_values(array_unique(array_map(intval(...), $agentIds)));

        if ($agentIds === []) {
            return [];
        }

        $allowed = LeadForm::assignableAgentIds($locationId, $agentIds);

        if (count($allowed) !== count($agentIds)) {
            throw ValidationException::withMessages([
                'agents' => 'One or more agents cannot be assigned to this lead.',
            ]);
        }

        return $allowed;
    }
}
