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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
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
                    ->maxLength(SavedList::MaxNameLength),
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

                if (mb_strlen($name) > SavedList::MaxNameLength) {
                    $this->failSavedList($schema, 'name', 'The name must be '.SavedList::MaxNameLength.' characters or fewer.');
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

                $payload = $this->captureSavedListPayload();

                if ($payload === null) {
                    $this->failSavedList($schema, 'name', 'This list is too large to save.');
                }

                try {
                    SavedList::query()->create([
                        'user_id' => $user->id,
                        'location_id' => $locationId,
                        'resource' => SavedList::ResourceLeads,
                        'name' => $name,
                        'is_shared' => $shared,
                        'payload' => $payload,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    $this->failSavedList(
                        $schema,
                        'name',
                        $shared
                            ? 'This office already has a shared list with this name.'
                            : 'You already have a list with this name.',
                    );
                }

                Notification::make()
                    ->title('Saved list "'.e($name).'".')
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
                    ->title('Opened "'.e($list->name).'".')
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
            ->visible(fn (): bool => $this->deletableSavedLists()->exists())
            ->schema([
                Select::make('saved_list_id')
                    ->label('List')
                    ->options(fn (): array => $this->deletableSavedListOptions())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data, Schema $schema): void {
                $user = $this->savedListActor();
                $list = $this->findDeletableSavedList($user, $data['saved_list_id'] ?? null);

                if (! $list instanceof SavedList || ! $user->can('delete', $list)) {
                    $this->failSavedList($schema, 'saved_list_id', 'You cannot delete this list.');
                }

                $name = $list->name;
                $list->delete();

                Notification::make()
                    ->title('Deleted saved list "'.e($name).'".')
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array{filters: array<string, mixed>, tab: string|null, search: string, sort: string|null}|null
     */
    private function captureSavedListPayload(): ?array
    {
        return SavedList::sanitizePayload(
            [
                'filters' => is_array($this->tableFilters) ? $this->tableFilters : [],
                'tab' => is_string($this->activeTab) ? $this->activeTab : null,
                'search' => is_string($this->tableSearch) ? $this->tableSearch : '',
                'sort' => is_string($this->tableSort) ? $this->tableSort : null,
            ],
            array_keys($this->getTable()->getFilters(withHidden: true)),
            array_keys($this->getTabs()),
            $this->sortableColumns(),
        );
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

        $viewer = auth()->user();

        if (
            $list->is_shared
            && $list->location_id !== null
            && $viewer instanceof User
            && $viewer->seesAllOffices()
            && in_array('location_id', $knownFilters, true)
        ) {
            $filters['location_id'] = ['value' => $list->location_id];
        }

        $tabs = array_keys($this->getTabs());
        $tab = is_string($payload['tab']) && in_array($payload['tab'], $tabs, true)
            ? $payload['tab']
            : null;

        $search = is_string($payload['search'])
            ? Str::limit(trim($payload['search']), SavedList::MaxSearchLength, '')
            : '';
        $sort = SavedList::sanitizeSort($payload['sort'], $this->sortableColumns());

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

    /**
     * @return list<string>
     */
    private function sortableColumns(): array
    {
        return collect($this->getTable()->getColumns())
            ->filter(fn (Column $column): bool => $column->isSortable())
            ->map(fn (Column $column): string => $column->getName())
            ->values()
            ->all();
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
     * @return Builder<SavedList>
     */
    private function deletableSavedLists(): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return SavedList::query()->whereRaw('0 = 1');
        }

        return SavedList::query()
            ->deletableBy($user)
            ->where('resource', SavedList::ResourceLeads);
    }

    /**
     * @return array<int|string, string>
     */
    private function deletableSavedListOptions(): array
    {
        return $this->deletableSavedLists()
            ->with('office')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (SavedList $list): array => [$list->id => $list->optionLabel()])
            ->all();
    }

    private function findDeletableSavedList(User $user, mixed $id): ?SavedList
    {
        if (! is_numeric($id)) {
            return null;
        }

        $list = SavedList::query()
            ->deletableBy($user)
            ->where('resource', SavedList::ResourceLeads)
            ->whereKey((int) $id)
            ->first();

        return $list instanceof SavedList ? $list : null;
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
