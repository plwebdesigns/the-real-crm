<?php

namespace App\Support;

use App\Enums\AuditEvent;
use App\Enums\LeadImportAssignmentMode;
use App\Enums\LeadImportDuplicateMode;
use App\Enums\LeadImportRowOutcome;
use App\Enums\LeadImportStatus;
use App\Enums\UserRole;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadImportRow;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\User;
use App\Notifications\LeadImportFinished;
use App\Notifications\NewLeadAssigned;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class LeadImportProcessor
{
    public function __construct(
        private CsvTableReader $reader,
        private LeadRowCompiler $compiler,
        private LeadRouter $router,
        private ActionPlanEnroller $enroller,
    ) {}

    /**
     * Process the next chunk. Returns how many rows this call handled.
     */
    public function processChunk(LeadImport $import): int
    {
        $import->refresh();
        $previousUserId = Auth::id();

        if ($import->user instanceof User) {
            Auth::login($import->user);
        }

        try {
            return $this->processChunkAsActor($import);
        } finally {
            if ($previousUserId !== null) {
                Auth::loginUsingId($previousUserId);
            } else {
                Auth::logout();
            }
        }
    }

    public function complete(LeadImport $import): void
    {
        $updated = LeadImport::query()
            ->whereKey($import->id)
            ->whereIn('status', [LeadImportStatus::Pending, LeadImportStatus::Processing])
            ->update([
                'status' => LeadImportStatus::Completed->value,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return;
        }

        $import->refresh();
        $user = $import->user;

        app(AuditLogger::class)->record(
            AuditEvent::ImportCompleted,
            $import,
            metadata: [
                'filename' => $import->original_filename,
                'status' => $import->status instanceof LeadImportStatus ? $import->status->value : null,
            ],
            actor: $user,
            locationId: $import->location_id,
        );

        if ($user instanceof User) {
            $user->notify(new LeadImportFinished($import));
        }
    }

    private function processChunkAsActor(LeadImport $import): int
    {
        $import->load(['defaultStatus', 'defaultSource']);
        $defaultStatus = $import->defaultStatus;
        $defaultSource = $import->defaultSource;

        if (! $defaultStatus instanceof LeadStatus || ! $defaultSource instanceof LeadSource) {
            throw new CsvImportException('Choose a default status and source before importing.');
        }

        $this->noteEmptyRoundRobin($import);

        $table = $this->reader->readImport($import);
        $statuses = $this->compiler->indexLookups(LeadStatus::query()->orderBy('id')->get());
        $sources = $this->compiler->indexLookups(LeadSource::query()->orderBy('id')->get());
        $columnAgents = User::query()
            ->where('location_id', $import->location_id)
            ->where('role', UserRole::Agent)
            ->orderBy('id')
            ->get();

        $start = max(1, (int) $import->next_row);
        $processed = 0;

        foreach ($table->rows as $index => $record) {
            $rowNumber = $index + 1;

            if ($rowNumber < $start) {
                continue;
            }

            if ($processed >= LeadImport::CHUNK_SIZE) {
                break;
            }

            $this->processRow(
                $import,
                $rowNumber,
                $record,
                $table->headers,
                $defaultStatus,
                $defaultSource,
                $statuses,
                $sources,
                $columnAgents,
            );
            $processed++;
        }

        if ($processed > 0) {
            $import->increment('chunks_processed');
        }

        return $processed;
    }

    /**
     * @param  array<string, string>  $record
     * @param  list<string>  $headers
     * @param  array<string, LeadStatus>  $statuses
     * @param  array<string, LeadSource>  $sources
     * @param  Collection<int, User>  $columnAgents
     */
    private function processRow(
        LeadImport $import,
        int $rowNumber,
        array $record,
        array $headers,
        LeadStatus $defaultStatus,
        LeadSource $defaultSource,
        array $statuses,
        array $sources,
        Collection $columnAgents,
    ): void {
        try {
            $notify = null;
            $write = function () use (
                $import,
                $rowNumber,
                $record,
                $headers,
                $defaultStatus,
                $defaultSource,
                $statuses,
                $sources,
                $columnAgents,
                &$notify,
            ): void {
                $notify = DB::transaction(fn (): ?array => $this->writeRow(
                    $import,
                    $rowNumber,
                    $record,
                    $headers,
                    $defaultStatus,
                    $defaultSource,
                    $statuses,
                    $sources,
                    $columnAgents,
                ));
            };

            if ($import->enroll_action_plans) {
                $write();
            } else {
                $this->enroller->withoutAutomaticEnrollment($write);
            }

            if (is_array($notify) && $notify['agent'] instanceof User && $notify['lead'] instanceof Lead) {
                try {
                    $notify['agent']->notify(new NewLeadAssigned($notify['lead']));
                } catch (Throwable $exception) {
                    Log::warning('Import assignment notification failed.', [
                        'lead_import_id' => $import->id,
                        'lead_id' => $notify['lead']->id,
                        'exception' => $exception::class,
                    ]);
                }
            }
        } catch (Throwable $exception) {
            Log::error('Lead import row failed.', [
                'lead_import_id' => $import->id,
                'row_number' => $rowNumber,
                'exception' => $exception::class,
            ]);

            if (! LeadImportRow::query()->where('lead_import_id', $import->id)->where('row_number', $rowNumber)->exists()) {
                DB::transaction(fn () => $this->store(
                    $import,
                    $rowNumber,
                    LeadImportRowOutcome::Failed,
                    'The row could not be imported.',
                    [],
                    null,
                    false,
                    null,
                    null,
                ));
            }
        }
    }

    /**
     * @param  array<string, string>  $record
     * @param  list<string>  $headers
     * @param  array<string, LeadStatus>  $statuses
     * @param  array<string, LeadSource>  $sources
     * @param  Collection<int, User>  $columnAgents
     * @return array{lead: Lead, agent: User}|null
     */
    private function writeRow(
        LeadImport $import,
        int $rowNumber,
        array $record,
        array $headers,
        LeadStatus $defaultStatus,
        LeadSource $defaultSource,
        array $statuses,
        array $sources,
        Collection $columnAgents,
    ): ?array {
        $import->refresh();

        if (LeadImportRow::query()->where('lead_import_id', $import->id)->where('row_number', $rowNumber)->exists()) {
            LeadImport::query()
                ->whereKey($import->id)
                ->where('next_row', '<=', $rowNumber)
                ->update(['next_row' => $rowNumber + 1]);

            return null;
        }

        $compiled = $this->compiler->compile(
            $record,
            $headers,
            $import->mapping ?? [],
            $defaultStatus,
            $defaultSource,
            $statuses,
            $sources,
        );

        if (! $compiled->valid) {
            $this->store(
                $import,
                $rowNumber,
                LeadImportRowOutcome::Failed,
                implode(' ', $compiled->errors),
                $compiled->warnings,
                null,
                false,
                $compiled->externalId,
                null,
            );

            return null;
        }

        $match = Lead::findDuplicateInOffice((int) $import->location_id, $compiled->email, $compiled->phone);

        if ($match instanceof Lead && $import->duplicate_mode === LeadImportDuplicateMode::Skip) {
            $this->store(
                $import,
                $rowNumber,
                LeadImportRowOutcome::Skipped,
                $match->trashed() ? 'duplicate_trashed' : 'duplicate',
                $compiled->warnings,
                $match,
                $match->trashed(),
                $compiled->externalId,
                null,
            );

            return null;
        }

        if ($match instanceof Lead) {
            return $this->enroller->withoutAutomaticEnrollment(
                fn (): ?array => $this->updateLead($import, $rowNumber, $compiled, $match, $columnAgents),
            );
        }

        return $this->createLead($import, $rowNumber, $compiled, $columnAgents);
    }

    /**
     * @param  Collection<int, User>  $columnAgents
     * @return array{lead: Lead, agent: User}|null
     */
    private function createLead(LeadImport $import, int $rowNumber, CompiledLeadRow $compiled, Collection $columnAgents): ?array
    {
        $attributes = Arr::except($compiled->createAttributes, ['created_at']);
        $attributes['location_id'] = $import->location_id;

        $lead = new Lead;
        $lead->fill($attributes);

        if (isset($compiled->createAttributes['created_at'])) {
            $lead->created_at = $compiled->createAttributes['created_at'];
            $lead->updated_at = $compiled->createAttributes['created_at'];
        }

        $lead->save();
        $this->writeActivities($lead, $compiled);
        [$agent, $warning] = $this->assignOnCreate($import, $lead, $compiled, $columnAgents);

        if ($import->enroll_action_plans) {
            $fresh = $lead->fresh();

            if ($fresh instanceof Lead) {
                $this->enroller->flushNewLead($fresh);
            }
        }

        $warnings = $compiled->warnings;

        if ($warning !== null) {
            $warnings[] = $warning;
        }

        $this->store(
            $import,
            $rowNumber,
            LeadImportRowOutcome::Created,
            null,
            $warnings,
            $lead,
            false,
            $compiled->externalId,
            [
                'activity_ids' => $lead->activities()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
                'enrollment_ids' => $lead->actionPlanEnrollments()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
                'agents_added' => $agent instanceof User ? [(int) $agent->id] : [],
            ],
        );

        if ($import->notify_agents && $agent instanceof User) {
            return ['lead' => $lead, 'agent' => $agent];
        }

        return null;
    }

    /**
     * @param  Collection<int, User>  $columnAgents
     * @return array{lead: Lead, agent: User}|null
     */
    private function updateLead(
        LeadImport $import,
        int $rowNumber,
        CompiledLeadRow $compiled,
        Lead $lead,
        Collection $columnAgents,
    ): ?array {
        $wasTrashed = $lead->trashed();
        $agentsBefore = $lead->agents()->orderBy('users.id')->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();
        $activitiesBefore = $lead->activities()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $enrollmentsBefore = $lead->actionPlanEnrollments()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $before = [];

        foreach ($compiled->updateAttributes as $field => $value) {
            $before[$field] = LeadImportSnapshot::value($field, $lead->getAttribute($field));
        }

        if ($wasTrashed) {
            $lead->restore();
        }

        $lead->fill(Arr::except($compiled->updateAttributes, ['created_at']));

        if (array_key_exists('created_at', $compiled->updateAttributes)) {
            $lead->created_at = $compiled->updateAttributes['created_at'];
        }

        $lead->location_id = $import->location_id;
        $lead->save();
        $this->writeActivities($lead, $compiled);
        [$added, $warning] = $this->assignOnUpdate($import, $lead, $compiled, $columnAgents);
        $lead->refresh();

        $after = [];

        foreach ($compiled->updateAttributes as $field => $value) {
            $after[$field] = LeadImportSnapshot::value($field, $lead->getAttribute($field));
        }

        $warnings = $compiled->warnings;

        if ($warning !== null) {
            $warnings[] = $warning;
        }

        $activityIds = array_values(array_diff(
            $lead->activities()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            $activitiesBefore,
        ));
        $enrollmentIds = array_values(array_diff(
            $lead->actionPlanEnrollments()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            $enrollmentsBefore,
        ));

        $this->store(
            $import,
            $rowNumber,
            LeadImportRowOutcome::Updated,
            null,
            $warnings,
            $lead,
            $wasTrashed,
            $compiled->externalId,
            [
                'before' => $before,
                'after' => $after,
                'was_trashed' => $wasTrashed,
                'agents_before' => $agentsBefore,
                'agents_added' => $added,
                'activity_ids' => $activityIds,
                'enrollment_ids' => $enrollmentIds,
            ],
        );

        return null;
    }

    private function writeActivities(Lead $lead, CompiledLeadRow $compiled): void
    {
        foreach ($compiled->activities as $activity) {
            $lead->activities()->create([
                'user_id' => null,
                'type' => $activity['type'],
                'body' => $activity['body'],
                'happened_at' => $activity['happened_at'] ?? $lead->created_at ?? now(),
            ]);
        }
    }

    /**
     * @param  Collection<int, User>  $columnAgents
     * @return array{0: User|null, 1: string|null}
     */
    private function assignOnCreate(LeadImport $import, Lead $lead, CompiledLeadRow $compiled, Collection $columnAgents): array
    {
        if ($import->assignment_mode === LeadImportAssignmentMode::RoundRobin) {
            $ids = collect($import->options['round_robin_agent_ids'] ?? []);
            $agent = $this->router->claimFromAgents($ids, $import);

            if ($agent instanceof User) {
                $this->attachAgent($lead, $agent);
            }

            return [$agent, null];
        }

        if (! $compiled->agentMapped) {
            return [null, null];
        }

        [$agent, $warning] = $this->resolveColumnAgent($columnAgents, $compiled->agentValue);

        if ($agent instanceof User) {
            $this->attachAgent($lead, $agent);
        }

        return [$agent, $warning];
    }

    /**
     * @param  Collection<int, User>  $columnAgents
     * @return array{0: list<int>, 1: string|null}
     */
    private function assignOnUpdate(LeadImport $import, Lead $lead, CompiledLeadRow $compiled, Collection $columnAgents): array
    {
        if ($import->assignment_mode !== LeadImportAssignmentMode::Column || ! $compiled->agentMapped || $compiled->agentValue === '') {
            return [[], null];
        }

        [$agent, $warning] = $this->resolveColumnAgent($columnAgents, $compiled->agentValue);

        if (! $agent instanceof User) {
            return [[], $warning];
        }

        $already = $lead->agents()->whereKey($agent->id)->exists();

        if (! $already) {
            $lead->agents()->attach($agent->id);
        }

        if ($lead->assigned_at === null) {
            $lead->forceFill(['assigned_at' => $agent->last_assigned_at ?? now()])->save();
        }

        return [$already ? [] : [(int) $agent->id], $warning];
    }

    private function attachAgent(Lead $lead, User $agent): void
    {
        $lead->agents()->syncWithoutDetaching([$agent->id]);
        $lead->forceFill([
            'assigned_at' => $agent->last_assigned_at ?? now(),
        ])->save();
    }

    /**
     * @param  Collection<int, User>  $agents
     * @return array{0: User|null, 1: string|null}
     */
    private function resolveColumnAgent(Collection $agents, string $value): array
    {
        if ($value === '') {
            return [null, 'No agent was in the column, so the lead is unassigned.'];
        }

        if (str_contains($value, '@')) {
            $email = Lead::normalizeEmail($value);
            $matches = $agents
                ->filter(fn (User $agent): bool => Lead::normalizeEmail($agent->email) === $email)
                ->values();
        } else {
            $name = Str::lower($value);
            $matches = $agents
                ->filter(fn (User $agent): bool => Str::lower($agent->name) === $name)
                ->values();
        }

        if ($matches->count() > 1) {
            return [null, "More than one agent matches \"{$value}\", so the lead is unassigned."];
        }

        $agent = $matches->first();

        if (! $agent instanceof User) {
            return [null, "No agent matches \"{$value}\", so the lead is unassigned."];
        }

        if ($agent->isDeactivated()) {
            return [null, "{$agent->name} is deactivated, so the lead is unassigned."];
        }

        return [$agent, null];
    }

    /**
     * @param  list<string>  $warnings
     * @param  array<string, mixed>|null  $snapshot
     */
    private function store(
        LeadImport $import,
        int $rowNumber,
        LeadImportRowOutcome $outcome,
        ?string $reason,
        array $warnings,
        ?Lead $lead,
        bool $wasTrashed,
        ?string $externalId,
        ?array $snapshot,
    ): void {
        LeadImportRow::query()->create([
            'lead_import_id' => $import->id,
            'row_number' => $rowNumber,
            'outcome' => $outcome,
            'reason' => $reason,
            'warnings' => $warnings === [] ? null : array_values(array_unique($warnings)),
            'lead_id' => $lead?->id,
            'was_trashed' => $wasTrashed,
            'external_id' => $externalId,
            'snapshot' => $snapshot,
        ]);

        $column = match ($outcome) {
            LeadImportRowOutcome::Created => 'created_count',
            LeadImportRowOutcome::Updated => 'updated_count',
            LeadImportRowOutcome::Skipped => 'skipped_count',
            LeadImportRowOutcome::Failed => 'failed_count',
        };

        LeadImport::query()->whereKey($import->id)->update([
            $column => DB::raw($column.' + 1'),
            'processed_rows' => DB::raw('processed_rows + 1'),
            'next_row' => $rowNumber + 1,
            'updated_at' => now(),
        ]);
    }

    private function noteEmptyRoundRobin(LeadImport $import): void
    {
        if ($import->assignment_mode !== LeadImportAssignmentMode::RoundRobin || (int) $import->chunks_processed !== 0) {
            return;
        }

        $ids = $import->options['round_robin_agent_ids'] ?? [];
        $available = User::query()
            ->whereIn('id', is_array($ids) ? $ids : [])
            ->where('location_id', $import->location_id)
            ->where('role', UserRole::Agent)
            ->where('routing_paused', false)
            ->whereNull('deactivated_at')
            ->exists();

        if ($available) {
            return;
        }

        $options = $import->options ?? [];
        $options['round_robin_unassigned'] = true;
        $import->forceFill(['options' => $options])->save();
    }
}
