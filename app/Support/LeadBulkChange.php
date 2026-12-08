<?php

namespace App\Support;

use App\Enums\AuditEvent;
use App\Enums\LeadActivityType;
use App\Enums\UserRole;
use App\Filament\Resources\Leads\Schemas\LeadForm;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\User;
use App\Support\Audit\AuditContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Applies one lead bulk change and writes a note only when a row changes.
 *
 * Status updates go through Eloquent so the existing status-change action
 * plan hook still runs. Reassignment does not send new-lead notifications.
 */
final class LeadBulkChange
{
    public const int MaxRecords = 200;

    /**
     * @param  Collection<int, Lead>  $leads
     * @return array{updated: int, skipped: int, capped: bool}
     */
    public function changeStatus(Collection $leads, User $actor, int $statusId, int $selectedCount): array
    {
        $batch = $this->beginAuditBatch();

        if ($this->exceedsCap($leads, $selectedCount)) {
            return $this->capped();
        }

        $skipped = $this->hiddenCount($leads, $selectedCount);

        if (! LeadStatus::query()->whereKey($statusId)->exists()) {
            return $this->result(0, $skipped + $leads->count());
        }

        $leads->load('status');
        $updated = 0;

        foreach ($leads as $lead) {
            if (! $lead instanceof Lead || ! $actor->can('update', $lead)) {
                $skipped++;

                continue;
            }

            $lead->lead_status_id = $statusId;

            if (! $lead->isDirty('lead_status_id')) {
                $skipped++;

                continue;
            }

            $from = $lead->status?->name ?? 'none';
            $lead->save();
            $lead->unsetRelation('status');
            $to = $lead->status?->name ?? 'none';

            $this->note($lead, $actor, "{$actor->name} changed the status from {$from} to {$to}.");
            $updated++;
        }

        return $this->result($updated, $skipped);
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @return array{updated: int, skipped: int, capped: bool}
     */
    public function changeSource(Collection $leads, User $actor, int $sourceId, int $selectedCount): array
    {
        $batch = $this->beginAuditBatch();

        if ($this->exceedsCap($leads, $selectedCount)) {
            return $this->capped();
        }

        $skipped = $this->hiddenCount($leads, $selectedCount);

        if (! LeadSource::query()->whereKey($sourceId)->exists()) {
            return $this->result(0, $skipped + $leads->count());
        }

        $leads->load('source');
        $updated = 0;

        foreach ($leads as $lead) {
            if (! $lead instanceof Lead || ! $actor->can('update', $lead)) {
                $skipped++;

                continue;
            }

            $lead->lead_source_id = $sourceId;

            if (! $lead->isDirty('lead_source_id')) {
                $skipped++;

                continue;
            }

            $from = $lead->source?->name ?? 'none';
            $lead->save();
            $lead->unsetRelation('source');
            $to = $lead->source?->name ?? 'none';

            $this->note($lead, $actor, "{$actor->name} changed the source from {$from} to {$to}.");
            $updated++;
        }

        return $this->result($updated, $skipped);
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @param  list<int>  $agentIds
     * @return array{updated: int, skipped: int, capped: bool, forbidden: bool}
     */
    public function assignAgents(Collection $leads, User $actor, string $mode, array $agentIds, int $selectedCount): array
    {
        $batch = $this->beginAuditBatch();

        if ($this->exceedsCap($leads, $selectedCount)) {
            return [
                'updated' => 0,
                'skipped' => 0,
                'capped' => true,
                'forbidden' => false,
            ];
        }

        if (! self::canReassign($actor)) {
            return [
                'updated' => 0,
                'skipped' => 0,
                'capped' => false,
                'forbidden' => true,
            ];
        }

        $skipped = $this->hiddenCount($leads, $selectedCount);
        $picked = $this->pickableAgentIds($actor, $agentIds);

        if ($picked === [] || ! in_array($mode, ['replace', 'add'], true)) {
            return [
                'updated' => 0,
                'skipped' => $skipped + $leads->count(),
                'capped' => false,
                'forbidden' => false,
            ];
        }

        $namesById = User::query()
            ->whereKey($picked)
            ->get()
            ->keyBy(fn (User $user): int => (int) $user->id);

        $leads->load('agents');
        $updated = 0;

        foreach ($leads as $lead) {
            if (! $lead instanceof Lead || ! $actor->can('update', $lead)) {
                $skipped++;

                continue;
            }

            $allowed = LeadForm::assignableAgentIds($lead->location_id, $picked);
            $current = $lead->agents
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->sort()
                ->values()
                ->all();

            if ($mode === 'replace') {
                $next = collect($allowed)->unique()->sort()->values()->all();

                if ($next === [] || $next === $current) {
                    $skipped++;

                    continue;
                }

                $lead->agents()->sync($next);
                $changedIds = $next;
                $body = "{$actor->name} replaced the assigned agents with {$this->namesFor($changedIds, $namesById)}.";
            } else {
                $toAdd = array_values(array_diff($allowed, $current));

                if ($toAdd === []) {
                    $skipped++;

                    continue;
                }

                $lead->agents()->syncWithoutDetaching($toAdd);
                $changedIds = $toAdd;
                $body = "{$actor->name} added {$this->namesFor($changedIds, $namesById)} to the assigned agents.";
            }

            if ($lead->assigned_at === null) {
                $lead->forceFill(['assigned_at' => now()])->save();
            }

            $this->note($lead, $actor, $body);
            $updated++;
        }

        return [
            'updated' => $updated,
            'skipped' => $skipped,
            'capped' => false,
            'forbidden' => false,
        ];
    }

    public static function canReassign(User $user): bool
    {
        return $user->isOfficeManager() || $user->isBroker() || $user->isSuperAdmin();
    }

    /**
     * Agents and brokers the actor may offer. Brokers have no office, so an
     * office manager's visibleTo() would hide them even though they can hold leads.
     *
     * @return array<int, string>
     */
    public static function agentOptions(): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User || ! self::canReassign($actor)) {
            return [];
        }

        return self::agentQuery($actor)
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @param  Collection<int, Lead>  $leads
     */
    /**
     * One batch id for every lead this call changes. Cleared when the caller returns.
     */
    private function beginAuditBatch(): object
    {
        $context = app(AuditContext::class);
        $context->batchId = (string) Str::ulid();
        $context->leadEvent = AuditEvent::BulkUpdated;

        return new class($context)
        {
            public function __construct(private AuditContext $context) {}

            public function __destruct()
            {
                $this->context->clearBatch();
            }
        };
    }

    private function exceedsCap(Collection $leads, int $selectedCount): bool
    {
        return $selectedCount > self::MaxRecords || $leads->count() > self::MaxRecords;
    }

    /**
     * @param  Collection<int, Lead>  $leads
     */
    private function hiddenCount(Collection $leads, int $selectedCount): int
    {
        return max(0, $selectedCount - $leads->count());
    }

    /**
     * @return array{updated: int, skipped: int, capped: bool}
     */
    private function capped(): array
    {
        return [
            'updated' => 0,
            'skipped' => 0,
            'capped' => true,
        ];
    }

    /**
     * @return array{updated: int, skipped: int, capped: bool}
     */
    private function result(int $updated, int $skipped): array
    {
        return [
            'updated' => $updated,
            'skipped' => $skipped,
            'capped' => false,
        ];
    }

    /**
     * @param  list<int>  $agentIds
     * @return list<int>
     */
    private function pickableAgentIds(User $actor, array $agentIds): array
    {
        $agentIds = array_values(array_unique(array_filter(
            $agentIds,
            fn (int $id): bool => $id > 0,
        )));

        if ($agentIds === []) {
            return [];
        }

        $allowed = self::agentQuery($actor)
            ->whereKey($agentIds)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_filter(
            $agentIds,
            fn (int $id): bool => in_array($id, $allowed, true),
        ));
    }

    /**
     * @return Builder<User>
     */
    private static function agentQuery(User $actor): Builder
    {
        $query = User::query()
            ->whereIn('role', [UserRole::Agent, UserRole::Broker])
            ->whereNull('deactivated_at');

        if ($actor->seesAllOffices()) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($actor): void {
            $query->where($query->qualifyColumn('location_id'), $actor->location_id)
                ->orWhere($query->qualifyColumn('role'), UserRole::Broker);
        });
    }

    /**
     * @param  list<int>  $ids
     * @param  Collection<int, User>  $namesById
     */
    private function namesFor(array $ids, Collection $namesById): string
    {
        return collect($ids)
            ->map(function (int $id) use ($namesById): string {
                $user = $namesById->get($id);

                return $user instanceof User ? $user->name : '';
            })
            ->filter(fn (string $name): bool => $name !== '')
            ->sort()
            ->values()
            ->implode(', ');
    }

    private function note(Lead $lead, User $actor, string $body): void
    {
        $lead->activities()->create([
            'user_id' => $actor->id,
            'type' => LeadActivityType::Note,
            'body' => $body,
            'happened_at' => now(),
        ]);
    }
}
