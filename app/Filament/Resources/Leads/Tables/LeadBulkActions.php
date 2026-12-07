<?php

namespace App\Filament\Resources\Leads\Tables;

use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\User;
use App\Support\LeadBulkChange;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

class LeadBulkActions
{
    public static function changeStatus(): BulkAction
    {
        return self::base('changeStatus', 'Change status', Heroicon::OutlinedArrowPath, 'status')
            ->schema([
                Select::make('lead_status_id')
                    ->label('Status')
                    ->options(fn (): array => LeadStatus::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data, BulkAction $action): void {
                $actor = self::actor();
                $records = self::recordsWithinCap($action);

                if (! $actor instanceof User || ! $records instanceof Collection) {
                    return;
                }

                self::notify(app(LeadBulkChange::class)->changeStatus(
                    $records,
                    $actor,
                    (int) ($data['lead_status_id'] ?? 0),
                    self::selectedCount($action),
                ));
            });
    }

    public static function changeSource(): BulkAction
    {
        return self::base('changeSource', 'Change source', Heroicon::OutlinedMegaphone, 'source')
            ->schema([
                Select::make('lead_source_id')
                    ->label('Source')
                    ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data, BulkAction $action): void {
                $actor = self::actor();
                $records = self::recordsWithinCap($action);

                if (! $actor instanceof User || ! $records instanceof Collection) {
                    return;
                }

                self::notify(app(LeadBulkChange::class)->changeSource(
                    $records,
                    $actor,
                    (int) ($data['lead_source_id'] ?? 0),
                    self::selectedCount($action),
                ));
            });
    }

    public static function assignAgents(): BulkAction
    {
        return self::base('assignAgents', 'Assign agents', Heroicon::OutlinedUserPlus, 'agents')
            ->visible(function (): bool {
                $user = auth()->user();

                return $user instanceof User && LeadBulkChange::canReassign($user);
            })
            ->schema([
                Select::make('mode')
                    ->label('Assignment')
                    ->options([
                        'replace' => 'Replace assigned agents',
                        'add' => 'Add to assigned agents',
                    ])
                    ->default('replace')
                    ->required(),
                Select::make('agent_ids')
                    ->label('Agents')
                    ->multiple()
                    ->options(fn (): array => LeadBulkChange::agentOptions())
                    ->searchable()
                    ->required()
                    ->helperText('Replace sets the list. Add keeps the agents already on the lead. At least one agent is required.'),
            ])
            ->action(function (array $data, BulkAction $action): void {
                $actor = self::actor();
                $records = self::recordsWithinCap($action);

                if (! $actor instanceof User || ! $records instanceof Collection) {
                    return;
                }

                $agentIds = collect($data['agent_ids'] ?? [])
                    ->map(fn (mixed $id): int => (int) $id)
                    ->filter(fn (int $id): bool => $id > 0)
                    ->values()
                    ->all();

                $result = app(LeadBulkChange::class)->assignAgents(
                    $records,
                    $actor,
                    (string) ($data['mode'] ?? ''),
                    $agentIds,
                    self::selectedCount($action),
                );

                if ($result['forbidden'] ?? false) {
                    Notification::make()
                        ->title('You cannot assign agents.')
                        ->danger()
                        ->send();

                    return;
                }

                self::notify($result);
            });
    }

    private static function base(string $name, string $label, Heroicon $icon, string $noun): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->fetchSelectedRecords(false)
            ->requiresConfirmation()
            ->modalHeading($label)
            ->modalDescription(fn (BulkAction $action): string => self::selectionDescription($noun, $action))
            ->modalSubmitActionLabel($label)
            ->deselectRecordsAfterCompletion();
    }

    private static function selectionDescription(string $noun, BulkAction $action): string
    {
        $count = self::selectedCount($action);
        $leads = $count === 1 ? 'lead' : 'leads';

        return "This changes the {$noun} of {$count} selected {$leads}.";
    }

    /**
     * Select-all tracks the rows the user turned off, so the count is the
     * filtered query minus those ids. A hand-picked selection is the id list,
     * including ids the query will skip.
     */
    private static function selectedCount(BulkAction $action): int
    {
        $livewire = $action->getLivewire();

        if (! is_object($livewire) || ! method_exists($livewire, 'getSelectedTableRecordsQuery')) {
            return 0;
        }

        if ($livewire->isTrackingDeselectedTableRecords ?? false) {
            return (int) $livewire->getSelectedTableRecordsQuery(shouldFetchSelectedRecords: false)->count();
        }

        if (is_array($livewire->selectedTableRecords ?? null)) {
            return count($livewire->selectedTableRecords);
        }

        return 0;
    }

    /**
     * Refuse an oversized selection before the matching leads are loaded.
     *
     * @return Collection<int, Lead>|null
     */
    private static function recordsWithinCap(BulkAction $action): ?Collection
    {
        if (self::selectedCount($action) > LeadBulkChange::MaxRecords) {
            self::notify([
                'updated' => 0,
                'skipped' => 0,
                'capped' => true,
            ]);

            return null;
        }

        $records = $action->getSelectedRecordsQuery()->get();

        return $records instanceof Collection ? $records : null;
    }

    /**
     * @param  array{updated: int, skipped: int, capped: bool}  $result
     */
    private static function notify(array $result): void
    {
        if ($result['capped']) {
            Notification::make()
                ->title('Select '.LeadBulkChange::MaxRecords.' leads or fewer.')
                ->danger()
                ->send();

            return;
        }

        $updated = $result['updated'];
        $skipped = $result['skipped'];
        $notification = Notification::make()
            ->title($updated === 1 ? 'Updated 1 lead.' : "Updated {$updated} leads.")
            ->success();

        if ($skipped > 0) {
            $notification->body($skipped === 1 ? '1 lead was skipped.' : "{$skipped} leads were skipped.");
        }

        $notification->send();
    }

    private static function actor(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
