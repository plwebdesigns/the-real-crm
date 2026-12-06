<?php

namespace App\Models;

use App\Enums\ActionPlanEndReason;
use App\Enums\BrokerageFeeType;
use App\Enums\SaleType;
use App\Support\ActionPlanEnroller;
use App\Support\SaleMilestoneScheduler;
use Carbon\CarbonInterface;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'lead_id',
    'location_id',
    'sale_status_id',
    'sale_type',
    'street_address',
    'city',
    'state',
    'postal_code',
    'price',
    'commission_percentage',
    'gross_commission',
    'brokerage_fee',
    'closed_at',
    'expected_close_at',
    'contracted_at',
])]
class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sale_type' => SaleType::class,
            'price' => 'decimal:2',
            'commission_percentage' => 'decimal:1',
            'gross_commission' => 'decimal:2',
            'brokerage_fee' => 'decimal:2',
            'closed_at' => 'date',
            'expected_close_at' => 'date',
            'contracted_at' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('lead_not_trashed', function (Builder $builder): void {
            $builder->whereHas('lead');
        });

        static::saving(function (Sale $sale): void {
            if ($sale->isDirty('lead_id')) {
                $sale->unsetRelation('lead');
            }

            if ($sale->lead?->type instanceof SaleType) {
                $sale->sale_type = $sale->lead->type;
            }

            if ($sale->lead?->location_id !== null) {
                $sale->location_id = $sale->lead->location_id;
            }

            $sale->gross_commission = self::grossCommissionFor(
                $sale->price,
                $sale->commission_percentage,
            );
            $sale->brokerage_fee = self::brokerageFeeFor($sale->gross_commission);
        });

        static::created(function (Sale $sale): void {
            $lead = $sale->lead;

            if ($lead instanceof Lead) {
                app(ActionPlanEnroller::class)->endActiveForLead($lead, ActionPlanEndReason::Sale);
            }
        });

        static::saved(function (Sale $sale): void {
            if (! $sale->wasChanged(['price', 'commission_percentage', 'brokerage_fee'])) {
                return;
            }

            $sale->agentAssignments()->get()->each(
                fn (SaleUser $assignment): bool => $assignment->save(),
            );
        });

        static::saved(function (Sale $sale): void {
            if (! $sale->wasRecentlyCreated && ! $sale->wasChanged(['contracted_at', 'expected_close_at', 'sale_status_id'])) {
                return;
            }

            app(SaleMilestoneScheduler::class)->sync($sale);
        });

        static::deleting(function (Sale $sale): void {
            $sale->documents()->get()->each(
                fn (SaleDocument $document): ?bool => $document->delete(),
            );
        });
    }

    public static function grossCommissionFor(mixed $price, mixed $percentage): string
    {
        return number_format(round(((float) $price) * ((float) $percentage) / 100, 2), 2, '.', '');
    }

    public static function brokerageFeeFor(mixed $grossCommission): string
    {
        $amount = (float) config('app.brokerage_fee');
        $type = BrokerageFeeType::from((string) config('app.brokerage_fee_type'));
        $gross = (float) $grossCommission;

        $fee = match ($type) {
            BrokerageFeeType::Percent => $gross * $amount / 100,
            BrokerageFeeType::Fixed => $amount,
        };

        return number_format(round(min(max($fee, 0), $gross), 2), 2, '.', '');
    }

    public static function remainingCommissionFor(mixed $grossCommission, mixed $brokerageFee): string
    {
        return number_format(round(max(0, ((float) $grossCommission) - ((float) $brokerageFee)), 2), 2, '.', '');
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsTo<SaleStatus, $this>
     */
    public function status(): BelongsTo
    {
        return $this->belongsTo(SaleStatus::class, 'sale_status_id');
    }

    /**
     * @return BelongsToMany<User, $this, SaleUser>
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(SaleUser::class)
            ->withPivot(['commission_percent', 'net_commission'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<SaleUser, $this>
     */
    public function agentAssignments(): HasMany
    {
        return $this->hasMany(SaleUser::class);
    }

    /**
     * @return HasMany<SaleDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(SaleDocument::class);
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * @return HasMany<SaleMilestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(SaleMilestone::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasMany<Showing, $this>
     */
    public function showings(): HasMany
    {
        return $this->hasMany(Showing::class);
    }

    public function isPending(): bool
    {
        return $this->statusSlug() === 'pending';
    }

    public function statusSlug(): ?string
    {
        if ($this->wasChanged('sale_status_id')) {
            $this->unsetRelation('status');
        }

        $this->loadMissing('status');

        return $this->status?->slug;
    }

    public function primaryAgent(): ?User
    {
        $assignment = $this->agentAssignments()
            ->orderByDesc('commission_percent')
            ->orderBy('id')
            ->first();

        return $assignment?->user;
    }

    public function formattedAddress(): string
    {
        return collect([$this->street_address, $this->city, $this->state, $this->postal_code])
            ->filter(fn (mixed $part): bool => filled($part))
            ->implode(', ');
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function assignedTo(Builder $query, User $user): Builder
    {
        return $query->whereHas(
            'agents',
            fn (Builder $agents): Builder => $agents->whereKey($user->id),
        );
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function closed(Builder $query): Builder
    {
        return $query->whereHas(
            'status',
            fn (Builder $status): Builder => $status->where('slug', 'closed'),
        );
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function closedInYear(Builder $query, int $year): Builder
    {
        return $query
            ->closed()
            ->whereYear('closed_at', $year);
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function closedBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query
            ->closed()
            ->whereDate($query->qualifyColumn('closed_at'), '>=', $start->toDateString())
            ->whereDate($query->qualifyColumn('closed_at'), '<=', $end->toDateString());
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function pending(Builder $query): Builder
    {
        return $query->whereHas(
            'status',
            fn (Builder $status): Builder => $status->where('slug', 'pending'),
        );
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function expectedToCloseBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query
            ->pending()
            ->whereDate($query->qualifyColumn('expected_close_at'), '>=', $start->toDateString())
            ->whereDate($query->qualifyColumn('expected_close_at'), '<=', $end->toDateString());
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllOffices()) {
            return $query;
        }

        $query->where($query->qualifyColumn('location_id'), $user->location_id);

        if ($user->canAdminister()) {
            return $query;
        }

        return $query->assignedTo($user);
    }

    /**
     * @param  Builder<Sale>  $query
     * @return Builder<Sale>
     */
    #[Scope]
    protected function inLocation(Builder $query, ?int $locationId): Builder
    {
        if ($locationId === null) {
            return $query;
        }

        return $query->where($query->qualifyColumn('location_id'), $locationId);
    }
}
