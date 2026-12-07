<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\SavedListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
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

    public const int MaxNameLength = 100;

    public const int MaxSearchLength = 255;

    public const int MaxPayloadBytes = 8000;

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
     * A shared list is offered only while its owner is active and can still
     * share with that office. The owner can still open their own copy.
     */
    public function isOfferedToOthers(): bool
    {
        if (! $this->is_shared || $this->location_id === null) {
            return false;
        }

        $owner = $this->user;
        $office = $this->office;

        if (! $owner instanceof User || $owner->isDeactivated() || ! $office instanceof Location) {
            return false;
        }

        return $owner->can('share', [self::class, $office]);
    }

    /**
     * Keep only the list state the Leads table understands, and reject a payload
     * that is too large to store.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $filterKeys
     * @param  list<string>  $tabs
     * @param  list<string>  $sortColumns
     * @return array{filters: array<string, mixed>, tab: string|null, search: string, sort: string|null}|null
     */
    public static function sanitizePayload(array $state, array $filterKeys, array $tabs, array $sortColumns): ?array
    {
        $filters = [];
        $rawFilters = $state['filters'] ?? [];

        if (is_array($rawFilters)) {
            foreach ($rawFilters as $name => $filterState) {
                if (! is_string($name) || ! in_array($name, $filterKeys, true) || ! is_array($filterState)) {
                    continue;
                }

                $filters[$name] = $filterState;
            }
        }

        $tab = is_string($state['tab'] ?? null) && in_array($state['tab'], $tabs, true)
            ? $state['tab']
            : null;
        $search = is_string($state['search'] ?? null)
            ? Str::limit(trim($state['search']), self::MaxSearchLength, '')
            : '';
        $sort = self::sanitizeSort(is_string($state['sort'] ?? null) ? $state['sort'] : null, $sortColumns);

        $payload = [
            'filters' => $filters,
            'tab' => $tab,
            'search' => $search,
            'sort' => $sort,
        ];

        $encoded = json_encode($payload);

        if (! is_string($encoded) || strlen($encoded) > self::MaxPayloadBytes) {
            return null;
        }

        return $payload;
    }

    /**
     * @param  list<string>  $sortColumns
     */
    public static function sanitizeSort(?string $sort, array $sortColumns): ?string
    {
        if ($sort === null || $sort === '') {
            return null;
        }

        $column = (string) str($sort)->before(':');
        $direction = str($sort)->contains(':')
            ? (string) str($sort)->after(':')
            : 'asc';

        if (! in_array($direction, ['asc', 'desc'], true) || ! in_array($column, $sortColumns, true)) {
            return null;
        }

        return $column.':'.$direction;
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
     * Personal lists of this user, plus shared lists whose owner can still
     * share with that office. Sharing does not change which leads the viewer
     * can query.
     *
     * @param  Builder<SavedList>  $query
     * @return Builder<SavedList>
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $query) use ($user): void {
            $query->where($query->qualifyColumn('user_id'), $user->id)
                ->orWhere(fn (Builder $query): Builder => $query->offeredTo($user));
        });
    }

    /**
     * Shared lists the viewer may see because the owner is still allowed to share them.
     *
     * @param  Builder<SavedList>  $query
     * @return Builder<SavedList>
     */
    #[Scope]
    protected function offeredTo(Builder $query, User $user): Builder
    {
        $query->where($query->qualifyColumn('is_shared'), true)
            ->whereNotNull($query->qualifyColumn('location_id'));

        if (! $user->seesAllOffices()) {
            $query->where($query->qualifyColumn('location_id'), $user->location_id);
        }

        return $query->whereHas('user', function (Builder $owners): void {
            $owners->whereNull($owners->qualifyColumn('deactivated_at'))
                ->where(function (Builder $owners): void {
                    $owners->whereIn($owners->qualifyColumn('role'), [
                        UserRole::Broker,
                        UserRole::SuperAdmin,
                    ])->orWhere(function (Builder $owners): void {
                        $owners->where($owners->qualifyColumn('role'), UserRole::OfficeManager)
                            ->whereColumn($owners->qualifyColumn('location_id'), 'saved_lists.location_id');
                    });
                });
        });
    }

    /**
     * Lists this person may delete: their own, plus shared lists in an office
     * they administer.
     *
     * @param  Builder<SavedList>  $query
     * @return Builder<SavedList>
     */
    #[Scope]
    protected function deletableBy(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $query) use ($user): void {
            $query->where($query->qualifyColumn('user_id'), $user->id);

            if ($user->isDeactivated()) {
                return;
            }

            if ($user->isBroker() || $user->isSuperAdmin()) {
                $query->orWhere($query->qualifyColumn('is_shared'), true);

                return;
            }

            if ($user->isOfficeManager() && $user->location_id !== null) {
                $query->orWhere(function (Builder $query) use ($user): void {
                    $query->where($query->qualifyColumn('is_shared'), true)
                        ->where($query->qualifyColumn('location_id'), $user->location_id);
                });
            }
        });
    }
}
