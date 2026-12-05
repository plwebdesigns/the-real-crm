<?php

namespace App\Filament\Resources\ActionPlans\Schemas;

use App\Enums\ActionPlanTrigger;
use App\Enums\SaleType;
use App\Enums\TaskType;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Support\FreeText;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ActionPlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Select::make('location_id')
                    ->label('Office')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->placeholder('Every office')
                    ->helperText('Leave blank for a firm-wide plan. Only a super admin can edit those.')
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices())
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated(fn (string $operation): bool => $operation === 'create'),
                Select::make('trigger_type')
                    ->label('Starts')
                    ->options(ActionPlanTrigger::class)
                    ->required()
                    ->live()
                    ->native(false),
                Select::make('trigger_lead_status_id')
                    ->label('Status')
                    ->options(fn (): array => LeadStatus::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->visible(fn (Get $get): bool => self::isStatusTrigger($get('trigger_type')))
                    ->required(fn (Get $get): bool => self::isStatusTrigger($get('trigger_type'))),
                Select::make('trigger_lead_type')
                    ->label('Lead type')
                    ->options(SaleType::class)
                    ->placeholder('Any type')
                    ->native(false),
                Select::make('trigger_lead_source_id')
                    ->label('Lead source')
                    ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->placeholder('Any source'),
                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true)
                    ->helperText('Turning this off removes open tasks for leads already on the plan. Completed tasks stay.'),
                Repeater::make('steps')
                    ->relationship()
                    ->orderColumn('position')
                    ->minItems(1)
                    ->defaultItems(0)
                    ->addActionLabel('Add step')
                    ->columnSpanFull()
                    ->helperText('Changing steps does not change tasks that were already created. {first_name} and {source} are filled in when a lead is enrolled.')
                    ->schema([
                        Select::make('task_type')
                            ->label('Task')
                            ->options(fn (): array => TaskType::followUpOptions())
                            ->required()
                            ->native(false),
                        TextInput::make('offset_amount')
                            ->label('Offset')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->minValue(0)
                            ->maxValue(3650)
                            ->helperText('Counted from enrollment.'),
                        Select::make('offset_unit')
                            ->label('Unit')
                            ->options([
                                'hours' => 'Hours',
                                'days' => 'Days',
                                'minutes' => 'Minutes',
                            ])
                            ->default('days')
                            ->required()
                            ->native(false),
                        Textarea::make('note_template')
                            ->label('Note')
                            ->required()
                            ->rows(2)
                            ->maxLength(FreeText::MAX_LENGTH)
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => self::storeOffset($data))
                    ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => self::storeOffset($data))
                    ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => self::fillOffset($data)),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizePlan(array $data): array
    {
        if (! self::isStatusTrigger($data['trigger_type'] ?? null)) {
            $data['trigger_lead_status_id'] = null;
        }

        if (array_key_exists('trigger_lead_type', $data) && blank($data['trigger_lead_type'])) {
            $data['trigger_lead_type'] = null;
        }

        if (array_key_exists('trigger_lead_source_id', $data) && blank($data['trigger_lead_source_id'])) {
            $data['trigger_lead_source_id'] = null;
        }

        if (array_key_exists('location_id', $data) && blank($data['location_id'])) {
            $data['location_id'] = null;
        }

        return $data;
    }

    private static function isStatusTrigger(mixed $trigger): bool
    {
        if ($trigger instanceof ActionPlanTrigger) {
            return $trigger === ActionPlanTrigger::StatusChange;
        }

        return $trigger === ActionPlanTrigger::StatusChange->value;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function storeOffset(array $data): array
    {
        $amount = is_numeric($data['offset_amount'] ?? null) ? (int) $data['offset_amount'] : 0;
        $unit = is_string($data['offset_unit'] ?? null) ? $data['offset_unit'] : 'days';
        $multiplier = match ($unit) {
            'minutes' => 1,
            'hours' => 60,
            default => 1440,
        };

        $data['offset_minutes'] = $amount * $multiplier;
        unset($data['offset_amount'], $data['offset_unit']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function fillOffset(array $data): array
    {
        $minutes = (int) ($data['offset_minutes'] ?? 0);

        if ($minutes % 1440 === 0) {
            $data['offset_amount'] = intdiv($minutes, 1440);
            $data['offset_unit'] = 'days';
        } elseif ($minutes % 60 === 0) {
            $data['offset_amount'] = intdiv($minutes, 60);
            $data['offset_unit'] = 'hours';
        } else {
            $data['offset_amount'] = $minutes;
            $data['offset_unit'] = 'minutes';
        }

        return $data;
    }
}
