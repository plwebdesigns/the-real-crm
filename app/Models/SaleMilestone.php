<?php

namespace App\Models;

use App\Enums\MilestoneAnchor;
use App\Enums\MilestoneStatus;
use App\Enums\TaskType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\SaleMilestoneFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'sale_id',
    'name',
    'slug',
    'sort_order',
    'anchor',
    'offset_days',
    'is_required',
    'due_on',
    'due_date_overridden',
    'status',
    'completed_at',
    'completed_by',
    'notes',
])]
class SaleMilestone extends Model
{
    /** @use HasFactory<SaleMilestoneFactory> */
    use HasFactory;

    /**
     * Set while a task completion is writing this milestone, so the save
     * does not complete that task a second time.
     */
    public bool $syncingFromTask = false;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'sort_order' => 0,
        'is_required' => true,
        'due_date_overridden' => false,
        'status' => 'open',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'anchor' => MilestoneAnchor::class,
            'sort_order' => 'integer',
            'offset_days' => 'integer',
            'is_required' => 'boolean',
            'due_on' => 'date',
            'due_date_overridden' => 'boolean',
            'status' => MilestoneStatus::class,
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (SaleMilestone $milestone): void {
            if ($milestone->syncingFromTask) {
                return;
            }

            $milestone->syncReminderTask();
        });
    }

    public function isOpen(): bool
    {
        return $this->status === MilestoneStatus::Open;
    }

    public function needsCloseDate(): bool
    {
        return $this->anchor === MilestoneAnchor::Close
            && $this->due_on === null
            && ! $this->due_date_overridden;
    }

    public function calculatedDueOn(Sale $sale): ?string
    {
        $anchorDate = match ($this->anchor) {
            MilestoneAnchor::Contract => $sale->contracted_at,
            MilestoneAnchor::Close => $sale->expected_close_at,
        };

        return $this->anchor->dueOn($anchorDate, $this->offset_days);
    }

    public function markCompleted(?User $actor): void
    {
        $this->finish(MilestoneStatus::Completed, $actor);
    }

    public function markSkipped(?User $actor): void
    {
        $this->finish(MilestoneStatus::Skipped, $actor);
    }

    /**
     * Keep the deadline task aligned with this step.
     *
     * A closed or cancelled sale does not get a new reminder. An undated step
     * drops an open reminder. Completing or skipping the step completes the task.
     */
    public function syncReminderTask(): void
    {
        $sale = $this->sale;

        if (! $sale instanceof Sale) {
            return;
        }

        $task = $this->task()->first();

        if (! $this->isOpen()) {
            $this->completeReminderTask($task);

            return;
        }

        if ($this->due_on === null || ! $sale->isPending()) {
            if ($this->due_on === null && $task instanceof Task && $task->isOpen()) {
                $task->deleteFromMilestone();
            }

            return;
        }

        $assignee = $sale->primaryAgent();

        if (! $assignee instanceof User) {
            if ($task instanceof Task && $task->isOpen() && $task->user_id !== null) {
                $task->keepAssignee = true;
                $task->user_id = null;
                $task->needs_admin_assignment = true;
                $task->save();
            }

            return;
        }

        $dueAt = CarbonImmutable::parse(
            $this->due_on->toDateString(),
            (string) config('app.timezone'),
        )->startOfDay();

        if (! $task instanceof Task) {
            $task = new Task;
            $task->keepAssignee = true;
            $task->fill([
                'lead_id' => $sale->lead_id,
                'sale_id' => $sale->id,
                'sale_milestone_id' => $this->id,
                'user_id' => $assignee->id,
                'type' => TaskType::Milestone,
                'due_at' => $dueAt,
                'notes' => $this->name,
            ]);
            $task->save();

            return;
        }

        if (! $task->isOpen()) {
            return;
        }

        $sameDue = $task->due_at instanceof CarbonInterface
            && $task->due_at->timezone((string) config('app.timezone'))->equalTo($dueAt);
        $sameAssignee = (int) $task->user_id === $assignee->id;

        if ($sameDue && $sameAssignee) {
            return;
        }

        $task->keepAssignee = true;
        $task->due_at = $dueAt;
        $task->user_id = $assignee->id;
        $task->save();
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /**
     * @return HasOne<Task, $this>
     */
    public function task(): HasOne
    {
        return $this->hasOne(Task::class);
    }

    /**
     * @param  Builder<SaleMilestone>  $query
     * @return Builder<SaleMilestone>
     */
    #[Scope]
    protected function open(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), MilestoneStatus::Open);
    }

    /**
     * @param  Builder<SaleMilestone>  $query
     * @return Builder<SaleMilestone>
     */
    #[Scope]
    protected function overdue(Builder $query): Builder
    {
        return $query
            ->open()
            ->whereNotNull($query->qualifyColumn('due_on'))
            ->whereDate($query->qualifyColumn('due_on'), '<', now()->toDateString());
    }

    /**
     * @param  Builder<SaleMilestone>  $query
     * @return Builder<SaleMilestone>
     */
    #[Scope]
    protected function dueThroughToday(Builder $query): Builder
    {
        return $query
            ->open()
            ->whereNotNull($query->qualifyColumn('due_on'))
            ->whereDate($query->qualifyColumn('due_on'), '<=', now()->toDateString());
    }

    /**
     * @param  Builder<SaleMilestone>  $query
     * @return Builder<SaleMilestone>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        return $query->whereHas(
            'sale',
            fn (Builder $sale): Builder => $sale->visibleTo($user),
        );
    }

    private function finish(MilestoneStatus $status, ?User $actor): void
    {
        if (! $this->isOpen()) {
            return;
        }

        $this->status = $status;
        $this->completed_at = now();
        $this->completed_by = $actor?->id;
        $this->save();
        $this->syncReminderTask();
    }

    private function completeReminderTask(?Task $task): void
    {
        if (! $task instanceof Task || ! $task->isOpen()) {
            return;
        }

        $actor = $this->completedBy;

        if (! $actor instanceof User) {
            $actor = $this->sale?->primaryAgent();
        }

        if (! $actor instanceof User) {
            $task->syncingFromMilestone = true;
            $task->keepAssignee = true;
            $task->completed_at = now();
            $task->save();

            return;
        }

        $task->syncingFromMilestone = true;
        $task->keepAssignee = true;
        $task->complete($actor);
    }
}
