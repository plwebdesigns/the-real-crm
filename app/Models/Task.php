<?php

namespace App\Models;

use App\Enums\MilestoneStatus;
use App\Enums\TaskType;
use Carbon\CarbonInterface;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'lead_id',
    'sale_id',
    'sale_milestone_id',
    'user_id',
    'action_plan_enrollment_id',
    'action_plan_step_id',
    'needs_admin_assignment',
    'type',
    'due_at',
    'notes',
    'completed_at',
    'reminder_sent_at',
])]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    /**
     * Plan enrollment sets the assignee itself. The authenticated user must
     * not replace that choice while the task is being created.
     */
    public bool $assigningFromPlan = false;

    /**
     * Milestone sync chooses the sale's agent. The signed-in user must not
     * replace that assignee.
     */
    public bool $keepAssignee = false;

    /**
     * Set while a milestone is completing this task, so the task does not
     * write the milestone status a second time.
     */
    public bool $syncingFromMilestone = false;

    /**
     * The milestone sync is the only caller allowed to remove a deadline task.
     */
    private static bool $deletingFromMilestone = false;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'needs_admin_assignment' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => TaskType::class,
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'needs_admin_assignment' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (Task $task): bool {
            if (self::$deletingFromMilestone) {
                return true;
            }

            return $task->type !== TaskType::Milestone || $task->sale_milestone_id === null;
        });

        static::saving(function (Task $task): void {
            if (! $task->assigningFromPlan && ! $task->keepAssignee) {
                $task->assignToAuthenticatedUser();
            }

            if ($task->exists && ($task->isDirty('due_at') || $task->isDirty('user_id'))) {
                $task->reminder_sent_at = null;
            }

            $task->assertRelationshipsAreValid();
        });
    }

    public function isOpen(): bool
    {
        return $this->completed_at === null;
    }

    /**
     * Remove a deadline task because its milestone no longer has a due date.
     * A person using the task list cannot take this path.
     */
    public function deleteFromMilestone(): bool
    {
        if ($this->type !== TaskType::Milestone || $this->sale_milestone_id === null) {
            return false;
        }

        self::$deletingFromMilestone = true;

        try {
            return (bool) $this->delete();
        } finally {
            self::$deletingFromMilestone = false;
        }
    }

    public function complete(User $completedBy): ?LeadActivity
    {
        return DB::transaction(function () use ($completedBy): ?LeadActivity {
            $task = static::query()->whereKey($this->getKey())->lockForUpdate()->first();

            if (! $task instanceof self || ! $task->isOpen()) {
                return null;
            }

            $task->syncingFromMilestone = $this->syncingFromMilestone;
            $task->keepAssignee = true;
            $task->completed_at = now();
            $task->save();

            if (! $task->syncingFromMilestone) {
                $task->completeLinkedMilestone($completedBy);
            }

            $activity = $task->lead()->firstOrFail()->activities()->create([
                'user_id' => $completedBy->id,
                'type' => $task->type->toActivityType(),
                'body' => $task->completedActivityBody(),
                'happened_at' => now(),
            ]);

            $this->refresh();

            return $activity;
        });
    }

    public function reopen(): void
    {
        if ($this->isOpen()) {
            return;
        }

        $this->completed_at = null;
        $this->save();
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<SaleMilestone, $this>
     */
    public function saleMilestone(): BelongsTo
    {
        return $this->belongsTo(SaleMilestone::class, 'sale_milestone_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<ActionPlanEnrollment, $this>
     */
    public function actionPlanEnrollment(): BelongsTo
    {
        return $this->belongsTo(ActionPlanEnrollment::class);
    }

    /**
     * @return BelongsTo<ActionPlanStep, $this>
     */
    public function actionPlanStep(): BelongsTo
    {
        return $this->belongsTo(ActionPlanStep::class);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    #[Scope]
    protected function open(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('completed_at'));
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    #[Scope]
    protected function completed(Builder $query): Builder
    {
        return $query->whereNotNull($query->qualifyColumn('completed_at'));
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    #[Scope]
    protected function assignedTo(Builder $query, User $user): Builder
    {
        return $query->whereBelongsTo($user);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        return $query->whereHas(
            'lead',
            fn (Builder $lead): Builder => $lead->visibleTo($user),
        );
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    #[Scope]
    protected function overdue(Builder $query): Builder
    {
        return $query
            ->open()
            ->where($query->qualifyColumn('due_at'), '<', now());
    }

    /**
     * Open or closed tasks with a due time at or before `$until`.
     *
     * Callers that need open tasks only should chain `open()`.
     *
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    #[Scope]
    protected function dueThrough(Builder $query, CarbonInterface $until): Builder
    {
        return $query->where($query->qualifyColumn('due_at'), '<=', $until);
    }

    /**
     * @param  Builder<Task>  $query
     * @return Builder<Task>
     */
    #[Scope]
    protected function dueForReminder(Builder $query): Builder
    {
        return $query
            ->whereHas('lead')
            ->open()
            ->whereNotNull($query->qualifyColumn('user_id'))
            ->where($query->qualifyColumn('due_at'), '<=', now())
            ->where(function (Builder $query): void {
                $query->whereNull($query->qualifyColumn('reminder_sent_at'))
                    ->orWhereColumn('reminder_sent_at', '<', 'due_at');
            })
            ->where(function (Builder $query): void {
                $query->where($query->qualifyColumn('type'), '!=', TaskType::Milestone->value)
                    ->orWhereNull($query->qualifyColumn('sale_id'))
                    ->orWhereHas(
                        'sale',
                        fn (Builder $sale): Builder => $sale->pending(),
                    );
            });
    }

    private function completeLinkedMilestone(User $completedBy): void
    {
        $milestone = $this->saleMilestone()->first();

        if (! $milestone instanceof SaleMilestone || ! $milestone->isOpen()) {
            return;
        }

        $milestone->syncingFromTask = true;
        $milestone->status = MilestoneStatus::Completed;
        $milestone->completed_at = now();
        $milestone->completed_by = $completedBy->id;
        $milestone->save();
    }

    private function assignToAuthenticatedUser(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        if (! $this->exists && $this->action_plan_enrollment_id !== null) {
            return;
        }

        if ($this->exists) {
            $wasQueued = (bool) $this->getOriginal('needs_admin_assignment');

            if ($wasQueued && is_numeric($this->user_id)) {
                if ($user->canAdminister() || (int) $this->user_id === $user->id) {
                    $this->needs_admin_assignment = false;

                    return;
                }
            }

            $this->user_id = $this->getOriginal('user_id');

            return;
        }

        $this->user_id = self::assigneeIdFor($user, $this->user_id);
    }

    /**
     * Office admins and super admins may assign a new task. Agents keep their own.
     */
    public static function assigneeIdFor(User $creator, mixed $requestedId): int
    {
        if ($creator->canAdminister() && is_numeric($requestedId)) {
            return (int) $requestedId;
        }

        return $creator->id;
    }

    private function assertRelationshipsAreValid(): void
    {
        if ($this->sale_id !== null) {
            $saleLeadId = Sale::query()->whereKey($this->sale_id)->value('lead_id');

            if ($saleLeadId === null || (int) $saleLeadId !== (int) $this->lead_id) {
                throw ValidationException::withMessages([
                    'sale_id' => 'The sale must belong to the selected lead.',
                ]);
            }
        }

        if ($this->user_id === null) {
            if ($this->needs_admin_assignment || $this->exists) {
                return;
            }

            throw ValidationException::withMessages([
                'user_id' => 'An assignee is required.',
            ]);
        }

        $leadLocationId = Lead::query()->whereKey($this->lead_id)->value('location_id');
        $assignee = User::query()->find($this->user_id);

        if (! $assignee instanceof User || ! $assignee->canAccessLocation(
            $leadLocationId === null ? null : (int) $leadLocationId,
        )) {
            throw ValidationException::withMessages([
                'user_id' => "The assignee must be able to access the lead's office.",
            ]);
        }
    }

    private function completedActivityBody(): string
    {
        $notes = trim((string) $this->notes);

        if ($notes !== '') {
            return $notes;
        }

        return 'Follow-up '.strtolower((string) $this->type->getLabel()).' completed.';
    }
}
