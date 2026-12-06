<?php

namespace App\Models;

use App\Enums\SaleType;
use Database\Factories\MilestoneTemplateFactory;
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
    'is_default',
    'sale_type',
])]
class MilestoneTemplate extends Model
{
    /** @use HasFactory<MilestoneTemplateFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_default' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'sale_type' => SaleType::class,
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (MilestoneTemplate $template): void {
            if (! $template->is_default || $template->location_id === null) {
                return;
            }

            static::query()
                ->where('location_id', $template->location_id)
                ->whereKeyNot($template->getKey())
                ->where('is_default', true)
                ->update(['is_default' => false]);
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
     * @return HasMany<MilestoneTemplateStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(MilestoneTemplateStep::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The office default that can stamp this sale. A typed default only matches that type.
     *
     * @param  Builder<MilestoneTemplate>  $query
     * @return Builder<MilestoneTemplate>
     */
    #[Scope]
    protected function defaultForSale(Builder $query, Sale $sale): Builder
    {
        return $query
            ->where($query->qualifyColumn('location_id'), $sale->location_id)
            ->where($query->qualifyColumn('is_default'), true)
            ->where(function (Builder $query) use ($sale): void {
                $query->whereNull('sale_type')
                    ->orWhere('sale_type', $sale->sale_type);
            });
    }

    /**
     * @param  Builder<MilestoneTemplate>  $query
     * @return Builder<MilestoneTemplate>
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
}
