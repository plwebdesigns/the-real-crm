<?php

namespace App\Filament\Resources\Tasks\Schemas;

use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Lead;
use App\Models\Sale;
use App\Models\Task;
use App\Models\User;
use App\Support\FreeText;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TaskForm
{
    public static function configure(Schema $schema, ?Model $owner = null): Schema
    {
        return $schema
            ->components([
                Select::make('lead_id')
                    ->label('Lead')
                    ->relationship(
                        'lead',
                        'last_name',
                        function (Builder $query): Builder {
                            $user = auth()->user();

                            if (! $user instanceof User) {
                                return $query->whereRaw('0 = 1');
                            }

                            return $query->visibleTo($user);
                        },
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Lead $record): string => $record->nameWithType(),
                    )
                    ->searchable(['first_name', 'last_name'])
                    ->preload()
                    ->required()
                    ->live()
                    ->visible(fn (): bool => ! $owner instanceof Lead && ! $owner instanceof Sale)
                    ->afterStateUpdated(fn (Set $set): mixed => $set('sale_id', null))
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            $user = auth()->user();
                            $lead = Lead::query()->find($value);

                            if (! $user instanceof User || ! $lead instanceof Lead || ! $user->can('view', $lead)) {
                                $fail('The selected lead is invalid.');
                            }
                        },
                    ]),
                Select::make('sale_id')
                    ->label('Sale')
                    ->options(function (Get $get) use ($owner): array {
                        $leadId = self::leadId($owner, $get);

                        if ($leadId === null) {
                            return [];
                        }

                        return Sale::query()
                            ->where('lead_id', $leadId)
                            ->orderBy('street_address')
                            ->pluck('street_address', 'id')
                            ->all();
                    })
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => ! $owner instanceof Sale)
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $owner): void {
                            if (blank($value)) {
                                return;
                            }

                            $belongsToLead = Sale::query()
                                ->whereKey($value)
                                ->where('lead_id', self::leadId($owner, $get))
                                ->exists();

                            if (! $belongsToLead) {
                                $fail('The sale must belong to the selected lead.');
                            }
                        },
                    ]),
                Select::make('user_id')
                    ->label('Assignee')
                    ->relationship(
                        'user',
                        'name',
                        function (Builder $query, Get $get) use ($owner): Builder {
                            $actor = auth()->user();

                            if (! $actor instanceof User) {
                                return $query->whereRaw('0 = 1');
                            }

                            $query->whereNull('deactivated_at')->orderBy('name');

                            $leadId = self::leadId($owner, $get);

                            if ($leadId === null) {
                                if ($actor->seesAllOffices()) {
                                    return $query;
                                }

                                return $query->where(function (Builder $query) use ($actor): void {
                                    $query->where('location_id', $actor->location_id)
                                        ->orWhere('role', UserRole::Broker);
                                });
                            }

                            $locationId = Lead::query()->whereKey($leadId)->value('location_id');

                            return $query->where(function (Builder $query) use ($locationId): void {
                                $query->where('role', UserRole::SuperAdmin)
                                    ->orWhere('role', UserRole::Broker);

                                if ($locationId !== null) {
                                    $query->orWhere('location_id', $locationId);
                                }
                            });
                        },
                    )
                    ->searchable()
                    ->preload()
                    ->default(fn (): ?int => auth()->id())
                    ->visible(fn (string $operation): bool => $operation === 'create' && self::canChooseAssignee())
                    ->required(fn (string $operation): bool => $operation === 'create' && self::canChooseAssignee())
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $owner): void {
                            if (blank($value) || ! is_numeric($value)) {
                                return;
                            }

                            $actor = auth()->user();
                            $assignee = User::query()->find($value);

                            if (! $actor instanceof User || ! $assignee instanceof User || ! User::query()->visibleTo($actor)->whereKey($assignee->id)->exists()) {
                                $fail('The selected assignee is invalid.');

                                return;
                            }

                            $leadId = self::leadId($owner, $get);
                            $locationId = $leadId === null
                                ? null
                                : Lead::query()->whereKey($leadId)->value('location_id');

                            if (! $assignee->canAccessLocation($locationId === null ? null : (int) $locationId)) {
                                $fail("The assignee must be able to access the lead's office.");
                            }
                        },
                    ]),
                Select::make('type')
                    ->options(function (?Task $record): array {
                        $options = TaskType::followUpOptions();

                        if ($record instanceof Task && $record->type === TaskType::Milestone) {
                            $options[TaskType::Milestone->value] = (string) $record->type->getLabel();
                        }

                        return $options;
                    })
                    ->disabled(fn (?Task $record): bool => $record?->type === TaskType::Milestone)
                    ->dehydrated(fn (?Task $record): bool => ! ($record instanceof Task && $record->type === TaskType::Milestone))
                    ->required(fn (?Task $record): bool => ! ($record instanceof Task && $record->type === TaskType::Milestone)),
                DateTimePicker::make('due_at')
                    ->label('Due')
                    ->seconds(false)
                    ->time(fn (?Task $record): bool => $record?->type !== TaskType::Milestone)
                    ->displayFormat(fn (?Task $record): string => $record?->type === TaskType::Milestone ? 'M j, Y' : 'M j, Y H:i')
                    ->disabled(fn (?Task $record): bool => $record?->type === TaskType::Milestone)
                    ->dehydrated(fn (?Task $record): bool => ! ($record instanceof Task && $record->type === TaskType::Milestone))
                    ->required(fn (?Task $record): bool => ! ($record instanceof Task && $record->type === TaskType::Milestone)),
                Textarea::make('notes')
                    ->rows(4)
                    ->maxLength(FreeText::MAX_LENGTH),
            ]);
    }

    private static function leadId(?Model $owner, Get $get): ?int
    {
        if ($owner instanceof Lead) {
            return $owner->id;
        }

        if ($owner instanceof Sale) {
            return $owner->lead_id;
        }

        $leadId = $get('lead_id');

        return is_numeric($leadId) ? (int) $leadId : null;
    }

    private static function canChooseAssignee(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canAdminister();
    }
}
