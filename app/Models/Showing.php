<?php

namespace App\Models;

use Database\Factories\ShowingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'lead_id',
    'sale_id',
    'user_id',
    'starts_at',
    'address',
    'notes',
])]
class Showing extends Model
{
    /** @use HasFactory<ShowingFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Showing $showing): void {
            $showing->assertRelationshipsAreValid();

            if (blank($showing->address)) {
                $showing->address = $showing->defaultAddress();
            }

            if ($showing->user_id === null) {
                $user = auth()->user();

                if ($user instanceof User) {
                    $showing->user_id = $user->id;
                }
            }
        });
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<Showing>  $query
     * @return Builder<Showing>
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
     * @param  Builder<Showing>  $query
     * @return Builder<Showing>
     */
    #[Scope]
    protected function assignedTo(Builder $query, User $user): Builder
    {
        return $query->whereBelongsTo($user);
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
            return;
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

    private function defaultAddress(): ?string
    {
        if ($this->sale_id !== null) {
            $sale = $this->relationLoaded('sale') ? $this->sale : Sale::query()->find($this->sale_id);

            if ($sale instanceof Sale) {
                $address = $sale->formattedAddress();

                if ($address !== '') {
                    return $address;
                }
            }
        }

        $lead = $this->relationLoaded('lead') ? $this->lead : Lead::query()->find($this->lead_id);
        $location = $lead instanceof Lead ? $lead->getAttribute('location') : null;

        return is_string($location) && $location !== '' ? $location : null;
    }
}
