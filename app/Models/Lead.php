<?php

namespace App\Models;

use App\Enums\SaleType;
use App\Support\ActionPlanEnroller;
use Carbon\CarbonInterface;
use Database\Factories\LeadFactory;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

#[Fillable([
    'first_name',
    'last_name',
    'email',
    'phone',
    'type',
    'lead_status_id',
    'lead_source_id',
    'location_id',
    'location',
    'property_type',
    'price_range',
    'bedrooms',
    'bathrooms',
    'garage',
    'pool',
    'notes',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SaleType::class,
            'bedrooms' => 'integer',
            'bathrooms' => 'decimal:1',
            'garage' => 'boolean',
            'pool' => 'boolean',
            'assigned_at' => 'datetime',
            'email_opt_out_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Lead $lead): void {
            if (! $lead->exists || $lead->isDirty('email')) {
                $lead->email_normalized = self::normalizeEmail($lead->email);
            }

            if (! $lead->exists || $lead->isDirty('phone')) {
                $lead->phone_digits = self::normalizePhone($lead->phone);
            }
        });

        static::created(function (Lead $lead): void {
            app(ActionPlanEnroller::class)->queueNewLead($lead);
        });

        static::updated(function (Lead $lead): void {
            app(ActionPlanEnroller::class)->handleLeadUpdated($lead);
        });

        static::forceDeleting(function (Lead $lead): void {
            if ($lead->sale()->withoutGlobalScope('lead_not_trashed')->exists()) {
                throw ValidationException::withMessages([
                    'deleted_at' => 'A lead with a sale cannot be permanently deleted.',
                ]);
            }

            $lead->documents()->get()->each(
                fn (LeadDocument $document): ?bool => $document->delete(),
            );
        });
    }

    public static function normalizeEmail(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $email = Str::lower(trim($email));

        return $email === '' ? null : $email;
    }

    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return $digits === '' ? null : $digits;
    }

    /**
     * Intake and CSV import share this match. Email wins over phone.
     * Soft-deleted leads count, and a match is not restored.
     */
    public static function findDuplicateInOffice(int $locationId, ?string $email, ?string $phone): ?self
    {
        $email = self::normalizeEmail($email);
        $phone = self::normalizePhone($phone);

        if ($email !== null) {
            $match = self::query()
                ->withTrashed()
                ->where('location_id', $locationId)
                ->where('email_normalized', $email)
                ->orderBy('id')
                ->first();

            if ($match instanceof self) {
                return $match;
            }
        }

        if ($phone === null) {
            return null;
        }

        $match = self::query()
            ->withTrashed()
            ->where('location_id', $locationId)
            ->where('phone_digits', $phone)
            ->orderBy('id')
            ->first();

        return $match instanceof self ? $match : null;
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function nameWithType(): string
    {
        return "{$this->full_name} ({$this->type->name})";
    }

    public function relatedType(): SaleType
    {
        return $this->type->relatedType();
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
    public function status(): BelongsTo
    {
        return $this->belongsTo(LeadStatus::class, 'lead_status_id');
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<IntakeEndpoint, $this>
     */
    public function intakeEndpoint(): BelongsTo
    {
        return $this->belongsTo(IntakeEndpoint::class);
    }

    /**
     * @return HasOne<Sale, $this>
     */
    public function sale(): HasOne
    {
        return $this->hasOne(Sale::class)->withoutGlobalScope('lead_not_trashed');
    }

    /**
     * @return HasMany<LeadActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(LeadActivity::class);
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * @return HasMany<Showing, $this>
     */
    public function showings(): HasMany
    {
        return $this->hasMany(Showing::class)->orderBy('starts_at')->orderBy('id');
    }

    /**
     * @return HasMany<ActionPlanEnrollment, $this>
     */
    public function actionPlanEnrollments(): HasMany
    {
        return $this->hasMany(ActionPlanEnrollment::class);
    }

    /**
     * @return HasMany<ActionPlanEnrollment, $this>
     */
    public function activeActionPlanEnrollments(): HasMany
    {
        return $this->actionPlanEnrollments()->active();
    }

    /**
     * @return HasMany<LeadDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(LeadDocument::class);
    }

    /**
     * @return HasOne<LeadActivity, $this>
     */
    public function latestActivity(): HasOne
    {
        return $this->hasOne(LeadActivity::class)->latestOfMany('happened_at');
    }

    /**
     * When the lead was last worked. A lead with no activity was last
     * touched when it was created.
     */
    public function lastTouchedAt(): ?CarbonInterface
    {
        $happenedAt = $this->latestActivity?->happened_at;

        if ($happenedAt instanceof CarbonInterface) {
            return $happenedAt;
        }

        return $this->created_at;
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(LeadUser::class)
            ->withTimestamps();
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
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
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function working(Builder $query): Builder
    {
        return $query->whereHas(
            'status',
            fn (Builder $status): Builder => $status->whereIn('slug', ['contacted', 'qualified']),
        );
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function lost(Builder $query): Builder
    {
        return $query->whereHas(
            'status',
            fn (Builder $status): Builder => $status->where('slug', 'lost'),
        );
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function closed(Builder $query): Builder
    {
        return $query->whereHas(
            'sale',
            fn (Builder $sale): Builder => $sale->closed(),
        );
    }

    /**
     * Leads created during the analytics cohort window.
     *
     * Close rate uses this cohort: a lead created outside the period cannot
     * move the period's close rate, including a lead that closed earlier.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function createdBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query
            ->whereDate($query->qualifyColumn('created_at'), '>=', $start->toDateString())
            ->whereDate($query->qualifyColumn('created_at'), '<=', $end->toDateString());
    }

    /**
     * Leads assigned during the analytics period. Speed to lead uses this
     * cohort: the clock starts at assignment, on the same inclusive dates as
     * the other analytics filters.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function assignedBetween(Builder $query, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return $query
            ->whereDate($query->qualifyColumn('assigned_at'), '>=', $start->toDateString())
            ->whereDate($query->qualifyColumn('assigned_at'), '<=', $end->toDateString());
    }

    /**
     * Working leads with no activity in the last `$days` days.
     *
     * Leads created inside that window are excluded so a new lead is not
     * stale before it has had time to be touched.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function staleWorking(Builder $query, int $days = 14): Builder
    {
        $cutoff = now()->subDays($days);

        return $query
            ->working()
            ->where($query->qualifyColumn('created_at'), '<=', $cutoff)
            ->whereDoesntHave(
                'activities',
                fn (Builder $activities): Builder => $activities->where('happened_at', '>=', $cutoff),
            );
    }

    /**
     * One scalar: the percent of leads in this query that have a closed sale.
     * Callers add the cohort and ownership constraints. Returns 0 when the
     * cohort is empty so the column can be sorted.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function selectClosedPercent(Builder $query): Builder
    {
        return $query->selectRaw(
            'case when count(*) = 0 then 0 else round(100.0 * sum(case when '.self::closedSaleExistsSql().' then 1 else 0 end) / count(*), 0) end',
        );
    }

    public static function closedSaleExistsSql(): string
    {
        return 'exists (select 1 from sales inner join sale_statuses on sale_statuses.id = sales.sale_status_id where sales.lead_id = leads.id and sale_statuses.slug = \'closed\')';
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAgent()) {
            $query->whereNull($query->qualifyColumn('deleted_at'));
        }

        if ($user->seesAllOffices()) {
            return $query;
        }

        $query->where($query->qualifyColumn('location_id'), $user->location_id);

        if ($user->seesOnlyAssignedLeads()) {
            return $query->assignedTo($user);
        }

        return $query;
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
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
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    #[Scope]
    protected function orderByLastTouched(Builder $query, string $direction = 'desc'): Builder
    {
        $direction = $direction === 'asc' ? 'asc' : 'desc';

        return $query->orderBy(
            LeadActivity::query()
                ->select('happened_at')
                ->whereColumn('lead_activities.lead_id', $query->qualifyColumn('id'))
                ->orderByDesc('happened_at')
                ->orderByDesc('id')
                ->limit(1),
            $direction,
        );
    }

    /**
     * Reserve the token used in this lead's Reply-To address.
     *
     * Existing leads receive one the first time someone emails them. Saving
     * quietly keeps that bookkeeping off the lead-updated hooks.
     */
    public function ensureReplyToken(): string
    {
        if (is_string($this->reply_token) && $this->reply_token !== '') {
            return $this->reply_token;
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $this->forceFill([
                    'reply_token' => Str::lower(Str::random(32)),
                ])->saveQuietly();

                return (string) $this->reply_token;
            } catch (UniqueConstraintViolationException) {
                $this->reply_token = null;
            }
        }

        throw new RuntimeException('A reply address could not be reserved for this lead.');
    }

    public function replyToAddress(): string
    {
        return 'lead-'.$this->reply_token.'@'.config('services.mailgun.inbound_domain');
    }

    public function unsubscribeUrl(): string
    {
        return URL::signedRoute(
            Filament::getDefaultPanel()->generateRouteName('leads.email.unsubscribe'),
            ['lead' => $this->getKey()],
        );
    }
}
