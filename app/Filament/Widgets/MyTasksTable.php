<?php

namespace App\Filament\Widgets;

use App\Enums\TaskType;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\TruncatedTextColumn;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class MyTasksTable extends TableWidget
{
    protected static ?int $sort = 4;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public bool $dueThroughToday = false;

    public function table(Table $table): Table
    {
        return $table
            ->heading($this->dueThroughToday ? 'Due today' : 'My tasks')
            ->description($this->dueThroughToday ? 'Open tasks due today or overdue' : null)
            ->query($this->openTasksQuery())
            ->columns([
                TextColumn::make('due_at')
                    ->label('Due')
                    ->dateTime(fn (Task $record): string => $record->type === TaskType::Milestone ? 'M j, Y' : 'M j, Y H:i:s')
                    ->sortable()
                    ->color(fn (Task $record): ?string => $record->due_at->lte(now()) ? 'danger' : null),
                TextColumn::make('type')
                    ->badge(),
                TextColumn::make('actionPlanEnrollment.plan.name')
                    ->label('Plan')
                    ->badge()
                    ->color('info')
                    ->placeholder('')
                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? 'Plan: '.$state : null),
                TextColumn::make('lead.last_name')
                    ->label('Lead')
                    ->formatStateUsing(
                        fn (?string $state, Task $record): string => $record->lead?->full_name ?? '',
                    ),
                TruncatedTextColumn::make(
                    'notes',
                    fn (Task $record): string => TaskResource::getRecordTitle($record->loadMissing('lead')) ?? 'Follow-up',
                ),
            ])
            ->defaultSort('due_at')
            ->recordActions([
                EditAction::make()
                    ->url(fn (Task $record): string => TaskResource::getUrl('edit', ['record' => $record])),
            ]);
    }

    /**
     * @return Builder<Task>
     */
    private function openTasksQuery(): Builder
    {
        $user = auth()->user();

        $query = Task::query()->with(['lead', 'user', 'actionPlanEnrollment.plan']);

        if (! $user instanceof User) {
            return $query->whereRaw('0 = 1');
        }

        $query = $query
            ->visibleTo($user)
            ->assignedTo($user)
            ->open();

        if ($this->dueThroughToday) {
            $query->dueThrough(now()->endOfDay());
        }

        return $query;
    }
}
