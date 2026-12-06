<?php

namespace App\Filament\Resources\Sales\RelationManagers;

use App\Models\MilestoneTemplate;
use App\Models\Sale;
use App\Models\SaleMilestone;
use App\Models\User;
use App\Support\FreeText;
use App\Support\SaleMilestoneScheduler;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MilestonesRelationManager extends RelationManager
{
    protected static string $relationship = 'milestones';

    protected static ?string $title = 'Milestones';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('due_on')
                    ->label('Due date'),
                Textarea::make('notes')
                    ->rows(3)
                    ->maxLength(FreeText::MAX_LENGTH),
            ]);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return self::userCan($ownerRecord, 'view');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->sortable(),
                TextColumn::make('due_on')
                    ->label('Due')
                    ->date()
                    ->placeholder(fn (SaleMilestone $record): string => $record->needsCloseDate() ? 'Needs a close date' : '—')
                    ->color(fn (SaleMilestone $record): ?string => $record->isOpen() && $record->due_on instanceof CarbonInterface && $record->due_on->toDateString() < now()->toDateString() ? 'danger' : null),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('notes')
                    ->limit(40)
                    ->placeholder('—'),
            ])
            ->defaultSort('sort_order')
            ->emptyStateHeading('No milestones')
            ->emptyStateDescription('Set a contract date to apply the office template, or apply one yourself.')
            ->headerActions([
                $this->applyTemplateAction(),
            ])
            ->recordActions([
                Action::make('complete')
                    ->label('Complete')
                    ->modalHeading(fn (SaleMilestone $record): string => 'Mark '.$record->name.' complete?')
                    ->visible(fn (SaleMilestone $record): bool => $record->isOpen())
                    ->authorize(fn (): bool => self::userCan($this->getOwnerRecord(), 'update'))
                    ->requiresConfirmation()
                    ->successNotificationTitle('Milestone completed.')
                    ->action(function (SaleMilestone $record, Action $action): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        $record->markCompleted($user);
                        $action->success();
                    }),
                Action::make('skip')
                    ->label('Skip')
                    ->visible(fn (SaleMilestone $record): bool => $record->isOpen())
                    ->authorize(fn (): bool => self::userCan($this->getOwnerRecord(), 'update'))
                    ->requiresConfirmation()
                    ->modalDescription('Skipped steps are not completed, and the deadline task is closed.')
                    ->successNotificationTitle('Milestone skipped.')
                    ->action(function (SaleMilestone $record, Action $action): void {
                        $user = auth()->user();

                        if (! $user instanceof User) {
                            return;
                        }

                        $record->markSkipped($user);
                        $action->success();
                    }),
                EditAction::make()
                    ->authorize(fn (): bool => self::userCan($this->getOwnerRecord(), 'update'))
                    ->mutateDataUsing(function (array $data, SaleMilestone $record): array {
                        $incoming = self::dateString($data['due_on'] ?? null);
                        $current = $record->due_on?->toDateString();

                        if ($incoming !== $current) {
                            $data['due_date_overridden'] = true;
                        }

                        $data['due_on'] = $incoming;

                        return $data;
                    }),
            ]);
    }

    private function applyTemplateAction(): Action
    {
        return Action::make('applyTemplate')
            ->label('Apply template')
            ->visible(fn (): bool => self::userCan($this->getOwnerRecord(), 'update') && $this->templateOptions() !== [])
            ->schema([
                Select::make('milestone_template_id')
                    ->label('Template')
                    ->options(fn (): array => $this->templateOptions())
                    ->required(),
                Select::make('mode')
                    ->label('When this sale already has milestones')
                    ->options([
                        SaleMilestoneScheduler::Missing => 'Add steps that are not on the sale yet',
                        SaleMilestoneScheduler::Replace => 'Replace every milestone',
                    ])
                    ->default(SaleMilestoneScheduler::Missing)
                    ->required()
                    ->helperText('Replacing removes the current milestones and their deadline tasks.'),
            ])
            ->action(function (array $data): void {
                $sale = $this->getOwnerRecord();

                if (! $sale instanceof Sale) {
                    return;
                }

                $template = MilestoneTemplate::query()
                    ->whereKey($data['milestone_template_id'] ?? null)
                    ->where('location_id', $sale->location_id)
                    ->first();

                if (! $template instanceof MilestoneTemplate) {
                    return;
                }

                $mode = $data['mode'] === SaleMilestoneScheduler::Replace
                    ? SaleMilestoneScheduler::Replace
                    : SaleMilestoneScheduler::Missing;

                app(SaleMilestoneScheduler::class)->apply($sale, $template, $mode);
            });
    }

    /**
     * @return array<int, string>
     */
    private function templateOptions(): array
    {
        $sale = $this->getOwnerRecord();

        if (! $sale instanceof Sale) {
            return [];
        }

        return MilestoneTemplate::query()
            ->where('location_id', $sale->location_id)
            ->where(function (Builder $query) use ($sale): void {
                $query->whereNull('sale_type')
                    ->orWhere('sale_type', $sale->sale_type);
            })
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private static function userCan(Model $ownerRecord, string $ability): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $ownerRecord instanceof Sale
            && $user->can($ability, $ownerRecord);
    }

    private static function dateString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
