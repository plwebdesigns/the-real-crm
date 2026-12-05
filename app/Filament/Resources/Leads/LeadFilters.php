<?php

namespace App\Filament\Resources\Leads;

use App\Enums\SaleType;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

final class LeadFilters
{
    /**
     * Table filters shared with the Leads list.
     *
     * @return array<int, SelectFilter>
     */
    public static function tableFilters(): array
    {
        return [
            SelectFilter::make('type')
                ->options(SaleType::class),
            SelectFilter::make('lead_status_id')
                ->label('Status')
                ->relationship('status', 'name'),
            SelectFilter::make('lead_source_id')
                ->label('Source')
                ->relationship('source', 'name'),
            SelectFilter::make('location_id')
                ->label('Location')
                ->relationship('office', 'name')
                ->searchable()
                ->preload()
                ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false),
            SelectFilter::make('agents')
                ->label('Agent')
                ->relationship(
                    'agents',
                    'name',
                    function (Builder $query): Builder {
                        $user = auth()->user();

                        return $user instanceof User
                            ? $query->visibleTo($user)
                            : $query->whereRaw('0 = 1');
                    },
                )
                ->searchable()
                ->preload(),
        ];
    }

    /**
     * Form selects for the Lead board, matching the list filters.
     *
     * @return array<int, Select>
     */
    public static function formComponents(): array
    {
        return [
            Select::make('type')
                ->label('Type')
                ->options(SaleType::class)
                ->placeholder('All types'),
            Select::make('lead_status_id')
                ->label('Status')
                ->options(fn (): array => LeadStatus::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->placeholder('All statuses'),
            Select::make('lead_source_id')
                ->label('Source')
                ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->placeholder('All sources'),
            Select::make('location_id')
                ->label('Location')
                ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->placeholder('All locations')
                ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false),
            Select::make('agents')
                ->label('Agent')
                ->options(function (): array {
                    $user = auth()->user();

                    if (! $user instanceof User) {
                        return [];
                    }

                    return User::query()
                        ->visibleTo($user)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all();
                })
                ->searchable()
                ->placeholder('All agents'),
        ];
    }

    /**
     * @param  Builder<Lead>  $query
     * @param  array<string, mixed>|null  $filters
     * @return Builder<Lead>
     */
    public static function apply(Builder $query, ?array $filters): Builder
    {
        $filters ??= [];

        $type = $filters['type'] ?? null;

        if (is_string($type) && $type !== '') {
            $query->where($query->qualifyColumn('type'), $type);
        }

        $statusId = self::nullableInt($filters['lead_status_id'] ?? null);

        if ($statusId !== null) {
            $query->where($query->qualifyColumn('lead_status_id'), $statusId);
        }

        $sourceId = self::nullableInt($filters['lead_source_id'] ?? null);

        if ($sourceId !== null) {
            $query->where($query->qualifyColumn('lead_source_id'), $sourceId);
        }

        $user = auth()->user();

        if ($user instanceof User && $user->seesAllOffices()) {
            $locationId = self::nullableInt($filters['location_id'] ?? null);

            if ($locationId !== null) {
                $query->where($query->qualifyColumn('location_id'), $locationId);
            }
        }

        $agentId = self::nullableInt($filters['agents'] ?? null);

        if ($agentId !== null) {
            $query->whereHas(
                'agents',
                fn (Builder $agents): Builder => $agents->whereKey($agentId),
            );
        }

        return $query;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }
}
