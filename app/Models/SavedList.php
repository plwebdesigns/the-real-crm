<?php

namespace App\Models;

use Database\Factories\SavedListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'user_id',
    'location_id',
    'resource',
    'name',
    'is_shared',
    'payload',
])]
class SavedList extends Model
{
    public const string ResourceLeads = 'leads';

    /** @use HasFactory<SavedListFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'resource' => self::ResourceLeads,
        'is_shared' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_shared' => 'boolean',
            'payload' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SavedList $list): void {
            if ($list->is_shared && $list->location_id === null) {
                throw ValidationException::withMessages([
                    'location_id' => 'Choose an office to share this list with.',
                ]);
            }

            if (! $list->is_shared) {
                $list->location_id = null;
            }

            $list->name_scope = self::nameScopeFor(
                (bool) $list->is_shared,
                (int) $list->user_id,
                $list->location_id === null ? null : (int) $list->location_id,
            );
        });
    }

    public static function nameScopeFor(bool $shared, int $userId, ?int $locationId): string
    {
        if ($shared) {
            return 'office:'.(int) $locationId;
        }

        return 'user:'.$userId;
    }

    /**
     * @return array{filters: array<string, mixed>, tab: string|null, search: string|null, sort: string|null}
     */
    public function normalizedPayload(): array
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $filters = $payload['filters'] ?? [];

        return [
            'filters' => is_array($filters) ? $filters : [],
            'tab' => is_string($payload['tab'] ?? null) ? $payload['tab'] : null,
            'search' => is_string($payload['search'] ?? null) ? $payload['search'] : null,
            'sort' => is_string($payload['sort'] ?? null) ? $payload['sort'] : null,
        ];
    }

    public function optionLabel(): string
    {
        if (! $this->is_shared) {
            return $this->name;
        }

        $office = $this->office?->name;

        if (! is_string($office) || $office === '') {
            return $this->name;
        }

        return "{$this->name} ({$office})";
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /**
     * Personal lists of this user, plus shared lists for offices they can see.
     * Sharing does not change which leads the viewer can query.
     *
     * @param  Builder<SavedList>  $query
     * @return Builder<SavedList>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $query) use ($user): void {
            $query->where($query->qualifyColumn('user_id'), $user->id)
                ->orWhere(function (Builder $query) use ($user): void {
                    $query->where($query->qualifyColumn('is_shared'), true);

                    if (! $user->seesAllOffices()) {
                        $query->where($query->qualifyColumn('location_id'), $user->location_id);
                    }
                });
        });
    }
}
