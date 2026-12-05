<?php

namespace App\Models;

use App\Enums\ActionPlanEndReason;
use App\Enums\ActionPlanTrigger;
use App\Enums\SaleType;
use App\Support\ActionPlanEnroller;
use Database\Factories\ActionPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'location_id',
    'name',
    'trigger_type',
    'trigger_lead_status_id',
    'trigger_lead_type',
    'trigger_lead_source_id',
    'is_active',
])]
class ActionPlan extends Model
{
    /** @use HasFactory<ActionPlanFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trigger_type' => ActionPlanTrigger::class,
            'trigger_lead_type' => SaleType::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updated(function (ActionPlan $plan): void {
            if ($plan->wasChanged('is_active') && ! $plan->is_active) {
                app(ActionPlanEnroller::class)->endActiveForPlan($plan, ActionPlanEndReason::Deactivated);
            }
        });

        static::deleting(function (ActionPlan $plan): void {
            app(ActionPlanEnroller::class)->endActiveForPlan($plan, ActionPlanEndReason::Deactivated);
        });
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /**
     * @return BelongsTo<LeadStatus, $this>
     */
    public function triggerStatus(): BelongsTo
    {
        return $this->belongsTo(LeadStatus::class, 'trigger_lead_status_id');
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function triggerSource(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'trigger_lead_source_id');
    }

    /**
     * @return HasMany<ActionPlanStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(ActionPlanStep::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<ActionPlanEnrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(ActionPlanEnrollment::class);
    }

    /**
     * @return HasMany<ActionPlanEnrollment, $this>
     */
    public function activeEnrollments(): HasMany
    {
        return $this->enrollments()->active();
    }

    public function appliesTo(Lead $lead): bool
    {
        return $this->location_id === null || (int) $this->location_id === (int) $lead->location_id;
    }

    /**
     * @param  Builder<ActionPlan>  $query
     * @return Builder<ActionPlan>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllOffices()) {
            return $query;
        }

        if ($user->isOfficeManager() && $user->location_id !== null) {
            return $query->where($query->qualifyColumn('location_id'), $user->location_id);
        }

        return $query->whereRaw('0 = 1');
    }

    /**
     * @param  Builder<ActionPlan>  $query
     * @return Builder<ActionPlan>
     */
    #[Scope]
    protected function inLocation(Builder $query, ?int $locationId): Builder
    {
        if ($locationId === null) {
            return $query;
        }

        return $query->where($query->qualifyColumn('location_id'), $locationId);
    }

    /**
     * Plans that can run for an office, including firm-wide plans.
     *
     * @param  Builder<ActionPlan>  $query
     * @return Builder<ActionPlan>
     */
    #[Scope]
    protected function forOffice(Builder $query, ?int $locationId): Builder
    {
        return $query->where(function (Builder $query) use ($locationId): void {
            $query->whereNull($query->qualifyColumn('location_id'));

            if ($locationId !== null) {
                $query->orWhere($query->qualifyColumn('location_id'), $locationId);
            }
        });
    }

    /**
     * Active plans whose trigger matches this lead.
     *
     * @param  Builder<ActionPlan>  $query
     * @return Builder<ActionPlan>
     */
    #[Scope]
    protected function matching(Builder $query, Lead $lead, ActionPlanTrigger $trigger): Builder
    {
        $query
            ->where($query->qualifyColumn('is_active'), true)
            ->where($query->qualifyColumn('trigger_type'), $trigger)
            ->forOffice($lead->location_id)
            ->where(function (Builder $query) use ($lead): void {
                $query->whereNull('trigger_lead_type')
                    ->orWhere('trigger_lead_type', $lead->type);
            })
            ->where(function (Builder $query) use ($lead): void {
                $query->whereNull('trigger_lead_source_id')
                    ->orWhere('trigger_lead_source_id', $lead->lead_source_id);
            });

        if ($trigger === ActionPlanTrigger::StatusChange) {
            $query->where($query->qualifyColumn('trigger_lead_status_id'), $lead->lead_status_id);
        }

        return $query;
    }
}
