<?php

namespace App\Models;

use App\Enums\ActionPlanEndReason;
use Database\Factories\ActionPlanEnrollmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'lead_id',
    'action_plan_id',
    'started_at',
    'ended_at',
    'end_reason',
    'active_slot',
])]
class ActionPlanEnrollment extends Model
{
    /** @use HasFactory<ActionPlanEnrollmentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'end_reason' => ActionPlanEndReason::class,
        ];
    }

    public function isActive(): bool
    {
        return $this->ended_at === null;
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<ActionPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(ActionPlan::class, 'action_plan_id');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * @param  Builder<ActionPlanEnrollment>  $query
     * @return Builder<ActionPlanEnrollment>
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('ended_at'));
    }
}
