<?php

namespace App\Support;

use App\Enums\ActionPlanEndReason;
use App\Enums\ActionPlanTrigger;
use App\Models\ActionPlan;
use App\Models\ActionPlanEnrollment;
use App\Models\ActionPlanStep;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Filament\Resources\Events\RecordCreated;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Starts and stops action-plan enrollments and the tasks they generate.
 *
 * A new lead is queued until its agents are known. Intake assigns the
 * round-robin agent after the lead row exists, then saves the lead again;
 * that update flushes the queue. A Filament create saves agents after the
 * lead, and {@see RecordCreated} flushes then.
 * If the lead is still unassigned when the surrounding transaction commits,
 * the queued callback starts the plan and flags the tasks for an admin.
 */
class ActionPlanEnroller
{
    /**
     * CSV import turns this on so a historical file does not enroll leads.
     * Intake and the lead form leave it off.
     */
    private static bool $suppressAutomaticEnrollment = false;

    public function __construct(private PendingActionPlanEnrollments $pending) {}

    public function suppressAutomaticEnrollment(bool $suppress = true): void
    {
        self::$suppressAutomaticEnrollment = $suppress;
    }

    public function automaticEnrollmentSuppressed(): bool
    {
        return self::$suppressAutomaticEnrollment;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutAutomaticEnrollment(callable $callback): mixed
    {
        $previous = self::$suppressAutomaticEnrollment;
        self::$suppressAutomaticEnrollment = true;

        try {
            return $callback();
        } finally {
            self::$suppressAutomaticEnrollment = $previous;
        }
    }

    public function queueNewLead(Lead $lead): void
    {
        if (self::$suppressAutomaticEnrollment) {
            return;
        }

        $leadId = (int) $lead->getKey();
        $this->pending->add($leadId);

        $flush = function () use ($leadId): void {
            $fresh = Lead::query()->find($leadId);

            if (! $fresh instanceof Lead) {
                $this->pending->pull($leadId);

                return;
            }

            $this->flushNewLead($fresh);
        };

        if ($this->insideApplicationTransaction()) {
            DB::afterCommit($flush);

            return;
        }

        defer($flush);
    }

    public function flushNewLead(Lead $lead): void
    {
        if (! $this->pending->pull((int) $lead->getKey())) {
            return;
        }

        $this->enrollForTrigger($lead, ActionPlanTrigger::NewLead);
        $this->enrollForTrigger($lead, ActionPlanTrigger::StatusChange);
    }

    public function handleLeadUpdated(Lead $lead): void
    {
        if (self::$suppressAutomaticEnrollment) {
            return;
        }

        if ($lead->trashed()) {
            return;
        }

        if ($lead->wasChanged('lead_status_id') && $this->leadIsLost($lead)) {
            $this->pending->pull((int) $lead->getKey());
            $this->endActiveForLead($lead, ActionPlanEndReason::Lost);

            return;
        }

        if ($lead->wasChanged('lead_status_id')) {
            $this->enrollForTrigger($lead, ActionPlanTrigger::StatusChange);
        }

        if ($this->pending->has((int) $lead->getKey()) && $lead->agents()->exists()) {
            $this->flushNewLead($lead);
        }

        $this->assignQueuedPlanTasks($lead);
    }

    public function enrollForTrigger(Lead $lead, ActionPlanTrigger $trigger): void
    {
        if ($this->leadIsLost($lead) || $lead->sale()->exists()) {
            return;
        }

        $enrolledBy = auth()->user();

        ActionPlan::query()
            ->matching($lead, $trigger)
            ->with('steps')
            ->orderBy('id')
            ->get()
            ->each(function (ActionPlan $plan) use ($lead, $enrolledBy): void {
                $this->enroll(
                    $lead,
                    $plan,
                    $enrolledBy instanceof User ? $enrolledBy : null,
                    rejectDuplicate: false,
                );
            });
    }

    /**
     * @param  (Closure(DateTimeInterface): DateTimeInterface)|null  $adjustTimestamp
     */
    public function enroll(
        Lead $lead,
        ActionPlan $plan,
        ?User $enrolledBy = null,
        ?DateTimeInterface $startedAt = null,
        ?Closure $adjustTimestamp = null,
        bool $rejectDuplicate = true,
    ): ?ActionPlanEnrollment {
        if (! $plan->is_active || ! $plan->appliesTo($lead)) {
            if ($rejectDuplicate) {
                throw ValidationException::withMessages([
                    'action_plan_id' => 'Choose an active plan for this lead\'s office.',
                ]);
            }

            return null;
        }

        $startedAt = $this->timestamp($startedAt ?? now(), $adjustTimestamp);

        try {
            return DB::transaction(function () use ($lead, $plan, $enrolledBy, $startedAt, $adjustTimestamp, $rejectDuplicate): ?ActionPlanEnrollment {
                $existing = ActionPlanEnrollment::query()
                    ->where('lead_id', $lead->id)
                    ->where('action_plan_id', $plan->id)
                    ->active()
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof ActionPlanEnrollment) {
                    if ($rejectDuplicate) {
                        throw ValidationException::withMessages([
                            'action_plan_id' => 'This lead is already enrolled in that plan.',
                        ]);
                    }

                    return null;
                }

                $enrollment = ActionPlanEnrollment::query()->create([
                    'lead_id' => $lead->id,
                    'action_plan_id' => $plan->id,
                    'started_at' => $startedAt,
                    'active_slot' => $lead->id.':'.$plan->id,
                ]);

                $this->createTasks($lead, $plan, $enrollment, $enrolledBy, $startedAt, $adjustTimestamp);

                return $enrollment;
            });
        } catch (UniqueConstraintViolationException) {
            if ($rejectDuplicate) {
                throw ValidationException::withMessages([
                    'action_plan_id' => 'This lead is already enrolled in that plan.',
                ]);
            }

            return null;
        }
    }

    public function end(ActionPlanEnrollment $enrollment, ActionPlanEndReason $reason): void
    {
        if (! $enrollment->isActive()) {
            return;
        }

        $enrollment->forceFill([
            'ended_at' => now(),
            'end_reason' => $reason,
            'active_slot' => null,
        ])->save();

        Task::query()
            ->whereBelongsTo($enrollment, 'actionPlanEnrollment')
            ->open()
            ->orderBy('id')
            ->get()
            ->each(fn (Task $task): ?bool => $task->delete());
    }

    public function endActiveForLead(Lead $lead, ActionPlanEndReason $reason): void
    {
        $lead->activeActionPlanEnrollments()
            ->orderBy('id')
            ->get()
            ->each(fn (ActionPlanEnrollment $enrollment): mixed => $this->end($enrollment, $reason));
    }

    public function endActiveForPlan(ActionPlan $plan, ActionPlanEndReason $reason): void
    {
        $plan->activeEnrollments()
            ->orderBy('id')
            ->get()
            ->each(fn (ActionPlanEnrollment $enrollment): mixed => $this->end($enrollment, $reason));
    }

    /**
     * Move open plan tasks that were waiting for an agent onto the lead's first agent.
     */
    public function assignQueuedPlanTasks(Lead $lead): void
    {
        $agent = $this->primaryAgent($lead);

        if (! $agent instanceof User) {
            return;
        }

        Task::query()
            ->whereBelongsTo($lead)
            ->where('needs_admin_assignment', true)
            ->whereNotNull('action_plan_enrollment_id')
            ->open()
            ->orderBy('id')
            ->get()
            ->each(function (Task $task) use ($agent): void {
                $task->assigningFromPlan = true;
                $task->user_id = $agent->id;
                $task->needs_admin_assignment = false;
                $task->save();
            });
    }

    public function leadIsLost(Lead $lead): bool
    {
        $lead->loadMissing('status');

        return $lead->status?->slug === 'lost';
    }

    /**
     * The first assigned agent, then the person who enrolled the lead.
     * Neither one leaves the task unassigned and flagged for an admin.
     */
    public function assigneeFor(Lead $lead, ?User $enrolledBy): ?User
    {
        $agent = $this->primaryAgent($lead);

        if ($agent instanceof User) {
            return $agent;
        }

        if ($enrolledBy instanceof User && $enrolledBy->canAccessLocation($lead->location_id)) {
            return $enrolledBy;
        }

        return null;
    }

    public function renderNote(Lead $lead, string $template): string
    {
        $lead->loadMissing('source');

        return strtr($template, [
            '{first_name}' => (string) $lead->first_name,
            '{source}' => (string) ($lead->source?->name ?? ''),
        ]);
    }

    /**
     * @param  (Closure(DateTimeInterface): DateTimeInterface)|null  $adjustTimestamp
     */
    private function createTasks(
        Lead $lead,
        ActionPlan $plan,
        ActionPlanEnrollment $enrollment,
        ?User $enrolledBy,
        CarbonInterface $startedAt,
        ?Closure $adjustTimestamp,
    ): void {
        $assignee = $this->assigneeFor($lead, $enrolledBy);
        $plan->loadMissing('steps');

        foreach ($plan->steps as $step) {
            if (! $step instanceof ActionPlanStep) {
                continue;
            }

            $dueAt = $this->timestamp($startedAt->addMinutes($step->offset_minutes), $adjustTimestamp);

            $task = new Task;
            $task->assigningFromPlan = true;
            $task->fill([
                'lead_id' => $lead->id,
                'user_id' => $assignee?->id,
                'type' => $step->task_type,
                'due_at' => $dueAt,
                'notes' => $this->renderNote($lead, $step->note_template),
                'action_plan_enrollment_id' => $enrollment->id,
                'action_plan_step_id' => $step->id,
                'needs_admin_assignment' => ! $assignee instanceof User,
            ]);
            $task->save();
        }
    }

    private function primaryAgent(Lead $lead): ?User
    {
        $agent = $lead->agents()->orderByPivot('id')->first();

        return $agent instanceof User && $agent->canAccessLocation($lead->location_id) ? $agent : null;
    }

    /**
     * @param  (Closure(DateTimeInterface): DateTimeInterface)|null  $adjustTimestamp
     */
    private function timestamp(DateTimeInterface $timestamp, ?Closure $adjustTimestamp): CarbonImmutable
    {
        if ($adjustTimestamp instanceof Closure) {
            $timestamp = $adjustTimestamp($timestamp);
        }

        return CarbonImmutable::parse($timestamp);
    }

    /**
     * The test suite wraps every test in a transaction. That wrapper must not
     * count, or a Filament save would start plans before agents are attached.
     */
    private function insideApplicationTransaction(): bool
    {
        if (DB::transactionLevel() === 0) {
            return false;
        }

        $manager = app()->bound('db.transactions') ? app('db.transactions') : null;

        if ($manager instanceof DatabaseTransactionsManager) {
            return DB::transactionLevel() > 1;
        }

        return true;
    }
}
