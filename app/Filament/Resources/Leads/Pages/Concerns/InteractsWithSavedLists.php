<?php

namespace App\Filament\Resources\Leads\Pages\Concerns;

use App\Models\Location;
use App\Models\SavedList;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait InteractsWithSavedLists
{
    /**
     * @return array<int, Action|ActionGroup>
     */
    protected function savedListHeaderActions(): array
    {
        return [
            ActionGroup::make([
                $this->saveSavedListAction(),
                $this->openSavedListAction(),
                $this->deleteSavedListAction(),
            ])
                ->label('Saved lists')
                ->icon(Heroicon::OutlinedBookmark)
                ->button(),
        ];
    }

    private function saveSavedListAction(): Action
    {
        return Action::make('saveSavedList')
            ->label('Save list')
            ->schema([
                TextInput::make('name')
                    ->label('Name')
                    ->required()
                    ->maxLength(100),
                Toggle::make('is_shared')
                    ->label(fn (): string => auth()->user()?->seesAllOffices() ? 'Share with an office' : 'Share with my office')
                    ->visible(fn (): bool => $this->canShareSavedLists())
                    ->live(),
                Select::make('location_id')
                    ->label('Office')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required()
                    ->validationMessages([
                        'required' => 'Choose an office to share this list with.',
                    ])
                    ->visible(fn (Get $get): bool => $this->canShareSavedLists()
                        && (auth()->user()?->seesAllOffices() ?? false)
                        && (bool) $get('is_shared')),
            ])
            ->action(function (array $data, Schema $schema): void {
                $user = $this->savedListActor();
                $name = trim((string) ($data['name'] ?? ''));

                if ($name === '') {
                    $this->failSavedList($schema, 'name', 'Enter a name for this list.');
                }

                $shared = (bool) ($data['is_shared'] ?? false);

                if ($shared && ! $user->can('share', SavedList::class)) {
                    $this->failSavedList($schema, 'is_shared', 'You cannot share a list.');
                }

                $locationId = null;

                if ($shared) {
                    $locationId = $this->sharedOfficeId($schema, $user, $data['location_id'] ?? null);
                }

                $scope = SavedList::nameScopeFor($shared, (int) $user->id, $locationId);
                $taken = SavedList::query()
                    ->where('resource', SavedList::ResourceLeads)
                    ->where('name_scope', $scope)
                    ->where('name', $name)
                    ->exists();

                if ($taken) {
                    $this->failSavedList(
                        $schema,
                        'name',
                        $shared
                            ? 'This office already has a shared list with this name.'
                            : 'You already have a list with this name.',
                    );
                }

                SavedList::query()->create([
                    'user_id' => $user->id,
                    'location_id' => $locationId,
                    'resource' => SavedList::ResourceLeads,
                    'name' => $name,
                    'is_shared' => $shared,
                    'payload' => $this->captureSavedListPayload(),
                ]);

                Notification::make()
                    ->title('Saved list "'.$name.'".')
                    ->success()
                    ->send();
            });
    }

    private function openSavedListAction(): Action
    {
        return Action::make('openSavedList')
            ->label('Open list')
            ->schema([
                Select::make('saved_list_id')
                    ->label('List')
                    ->options(fn (): array => $this->savedListOptions())
                    ->searchable()
                    ->required()
                    ->validationMessages([
                        'required' => 'Choose a list to open.',
                    ]),
            ])
            ->action(function (array $data, Schema $schema): void {
                $user = $this->savedListActor();
                $list = $this->findVisibleSavedList($user, $data['saved_list_id'] ?? null);

                if (! $list instanceof SavedList || ! $user->can('view', $list)) {
                    $this->failSavedList($schema, 'saved_list_id', 'Choose a list you can open.');
                }

                $this->applySavedList($list);

                Notification::make()
                    ->title('Opened "'.$list->name.'".')
                    ->success()
                    ->send();
            });
    }

    private function deleteSavedListAction(): Action
    {
        return Action::make('deleteSavedList')
            ->label('Delete list')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete saved list')
            ->modalDescription('This deletes the saved list. It does not delete any leads.')
            ->modalSubmitActionLabel('Delete list')
            ->visible(fn (): bool => SavedList::query()
                ->where('user_id', auth()->id())
                ->where('resource', SavedList::ResourceLeads)
                ->exists())
            ->schema([
                Select::make('saved_list_id')
                    ->label('List')
                    ->options(fn (): array => $this->ownedSavedListOptions())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data, Schema $schema): void {
                $user = $this->savedListActor();
                $list = $this->findVisibleSavedList($user, $data['saved_list_id'] ?? null);

                if (! $list instanceof SavedList || ! $user->can('delete', $list)) {
                    $this->failSavedList($schema, 'saved_list_id', 'You can only delete a list you saved.');
                }

                $name = $list->name;
                $list->delete();

                Notification::make()
                    ->title('Deleted saved list "'.$name.'".')
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function captureSavedListPayload(): array
    {
        return [
            'filters' => is_array($this->tableFilters) ? $this->tableFilters : [],
            'tab' => is_string($this->activeTab) ? $this->activeTab : null,
            'search' => is_string($this->tableSearch) ? $this->tableSearch : '',
            'sort' => is_string($this->tableSort) ? $this->tableSort : null,
        ];
    }

    private function applySavedList(SavedList $list): void
    {
        $payload = $list->normalizedPayload();
        $knownFilters = array_keys($this->getTable()->getFilters());
        $filters = [];

        foreach ($payload['filters'] as $name => $state) {
            if (! is_string($name) || ! in_array($name, $knownFilters, true) || ! is_array($state)) {
                continue;
            }

            $filters[$name] = $state;
        }

        $tabs = array_keys($this->getTabs());
        $tab = is_string($payload['tab']) && in_array($payload['tab'], $tabs, true)
            ? $payload['tab']
            : null;

        $search = is_string($payload['search']) ? Str::limit(trim($payload['search']), 255, '') : '';
        $sort = $this->allowedSort($payload['sort']);

        $this->tableFilters = $filters === [] ? null : $filters;
        $this->activeTab = $tab;
        $this->tableSearch = $search;
        $this->tableSort = $sort;
        $this->getTableFiltersForm()->fill($this->tableFilters ?? []);
        $this->resetPage();

        if ($this->getTable()->persistsFiltersInSession()) {
            session()->put($this->getTableFiltersSessionKey(), $this->tableFilters);
        }

        if ($this->getTable()->persistsSearchInSession()) {
            session()->put($this->getTableSearchSessionKey(), $this->tableSearch);
        }

        if ($this->getTable()->persistsSortInSession()) {
            session()->put($this->getTableSortSessionKey(), $this->tableSort);
        }
    }

    private function allowedSort(?string $sort): ?string
    {
        if ($sort === null || $sort === '') {
            return null;
        }

        $column = (string) str($sort)->before(':');
        $direction = str($sort)->contains(':')
            ? (string) str($sort)->after(':')
            : 'asc';

        if (! in_array($direction, ['asc', 'desc'], true)) {
            return null;
        }

        $allowed = collect($this->getTable()->getColumns())
            ->filter(fn (Column $column): bool => $column->isSortable())
            ->map(fn (Column $column): string => $column->getName())
            ->all();

        if (! in_array($column, $allowed, true)) {
            return null;
        }

        return $column.':'.$direction;
    }

    /**
     * @return array<int|string, string>
     */
    private function savedListOptions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return SavedList::query()
            ->visibleTo($user)
            ->where('resource', SavedList::ResourceLeads)
            ->with('office')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (SavedList $list): array => [$list->id => $list->optionLabel()])
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    private function ownedSavedListOptions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return SavedList::query()
            ->where('user_id', $user->id)
            ->where('resource', SavedList::ResourceLeads)
            ->orderBy('name')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    private function findVisibleSavedList(User $user, mixed $id): ?SavedList
    {
        if (! is_numeric($id)) {
            return null;
        }

        $list = SavedList::query()
            ->visibleTo($user)
            ->where('resource', SavedList::ResourceLeads)
            ->whereKey((int) $id)
            ->first();

        return $list instanceof SavedList ? $list : null;
    }

    private function sharedOfficeId(Schema $schema, User $user, mixed $submitted): int
    {
        if ($user->seesAllOffices()) {
            $office = is_numeric($submitted) ? Location::query()->find((int) $submitted) : null;

            if (! $office instanceof Location || ! $user->can('share', [SavedList::class, $office])) {
                $this->failSavedList($schema, 'location_id', 'Choose an office to share this list with.');
            }

            return (int) $office->id;
        }

        $office = $user->location;

        if (! $office instanceof Location || ! $user->can('share', [SavedList::class, $office])) {
            $this->failSavedList($schema, 'is_shared', 'You cannot share a list.');
        }

        return (int) $office->id;
    }

    private function canShareSavedLists(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->can('share', SavedList::class);
    }

    private function savedListActor(): User
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->can('create', SavedList::class)) {
            abort(403);
        }

        return $user;
    }

    private function failSavedList(Schema $schema, string $field, string $message): never
    {
        $path = $schema->getStatePath();
        $key = filled($path) ? $path.'.'.$field : $field;

        throw ValidationException::withMessages([
            $key => $message,
        ]);
    }
}
