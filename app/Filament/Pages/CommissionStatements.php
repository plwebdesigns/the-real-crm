<?php

namespace App\Filament\Pages;

use App\Enums\AnalyticsPeriod;
use App\Filament\Widgets\CommissionStatementTable;
use App\Models\Location;
use App\Models\User;
use App\Support\CommissionStatementBuilder;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

class CommissionStatements extends Dashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'commission-statements';

    protected static ?string $title = 'Commission statements';

    protected static ?string $navigationLabel = 'Statements';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    public static function canAccess(): bool
    {
        return auth()->user() instanceof User;
    }

    public function booted(): void
    {
        $filters = $this->filters ?? [];
        $changed = false;

        $period = $filters['period'] ?? null;

        if (! is_string($period) || ! AnalyticsPeriod::tryFrom($period) instanceof AnalyticsPeriod) {
            $filters['period'] = AnalyticsPeriod::YearToDate->value;
            $changed = true;
        }

        $user = auth()->user();

        if ($user instanceof User && ! $user->is_admin) {
            if ((int) ($filters['agent_id'] ?? 0) !== $user->id) {
                $filters['agent_id'] = $user->id;
                $changed = true;
            }
        } elseif ($user instanceof User && ! isset($filters['agent_id'])) {
            $filters['agent_id'] = $user->id;
            $changed = true;
        }

        if (! $changed) {
            return;
        }

        $this->filters = $filters;

        if ($this->persistsFiltersInSession()) {
            session()->put($this->getFiltersSessionKey(), $this->filters);
        }
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFiltersFormContentComponent(),
                $this->getWidgetsContentComponent(),
            ]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('period')
                    ->label('Period')
                    ->options(AnalyticsPeriod::options())
                    ->default(AnalyticsPeriod::YearToDate->value)
                    ->selectablePlaceholder(false)
                    ->native(false),
                Select::make('agent_id')
                    ->label('Agent')
                    ->options(fn (): array => $this->agentOptions())
                    ->searchable()
                    ->selectablePlaceholder(false)
                    ->native(false)
                    ->visible(function (): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->is_admin;
                    }),
                Select::make('location_id')
                    ->label('Location')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->placeholder('All locations')
                    ->visible(function (): bool {
                        $user = auth()->user();

                        return $user instanceof User && $user->is_super_admin;
                    }),
            ]);
    }

    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        return [
            CommissionStatementTable::class,
        ];
    }

    /**
     * @return array<int|string, string>
     */
    private function agentOptions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $locationId = null;

        if ($user->is_super_admin) {
            $selected = $this->filters['location_id'] ?? null;
            $locationId = is_numeric($selected) ? (int) $selected : null;
        }

        return User::query()
            ->visibleTo($user)
            ->inLocation($locationId)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function selectedPeriod(): AnalyticsPeriod
    {
        $period = $this->filters['period'] ?? null;

        if (! is_string($period)) {
            return AnalyticsPeriod::YearToDate;
        }

        return AnalyticsPeriod::tryFrom($period) ?? AnalyticsPeriod::YearToDate;
    }

    public function selectedAgent(): ?User
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        if (! $user->is_admin) {
            return $user;
        }

        $agentId = $this->filters['agent_id'] ?? null;

        if (! is_numeric($agentId)) {
            return null;
        }

        $agent = User::query()->find((int) $agentId);

        if (! $agent instanceof User) {
            return null;
        }

        if (! app(CommissionStatementBuilder::class)->viewerCanAccessAgent($user, $agent)) {
            return null;
        }

        return $agent;
    }

    public function selectedLocationId(): ?int
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->is_super_admin) {
            return null;
        }

        $locationId = $this->filters['location_id'] ?? null;

        if (! is_numeric($locationId)) {
            return null;
        }

        return (int) $locationId;
    }
}
