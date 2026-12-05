<?php

namespace App\Filament\Resources\Sales\Schemas;

use App\Enums\UsState;
use App\Models\Lead;
use App\Models\Sale;
use App\Models\SaleDocumentChecklistItem;
use App\Models\SaleStatus;
use App\Models\SaleUser;
use App\Models\User;
use App\Support\SaleDocumentChecklist;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class SaleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('lead_id')
                    ->label('Lead')
                    ->live()
                    ->relationship(
                        'lead',
                        'last_name',
                        function (Builder $query, Select $component): Builder {
                            $record = $component->getRecord();
                            $user = auth()->user();

                            if ($user instanceof User) {
                                $query->visibleTo($user);
                            }

                            return $query->where(function (Builder $leads) use ($record): void {
                                $leads->whereDoesntHave('sale');

                                if ($record instanceof Sale && filled($record->lead_id)) {
                                    $leads->orWhereKey($record->lead_id);
                                }
                            });
                        },
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Lead $record): string => $record->getFullNameAttribute(),
                    )
                    ->searchable(['first_name', 'last_name', 'email'])
                    ->preload()
                    ->required()
                    ->unique(ignoreRecord: true),
                Select::make('sale_status_id')
                    ->label('Status')
                    ->relationship('status', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->live()
                    ->rule(function (Select $component): Closure {
                        return function (string $attribute, mixed $value, Closure $fail) use ($component): void {
                            $record = $component->getRecord();
                            $sale = $record instanceof Sale ? $record : new Sale;

                            if (self::statusIsUnchanged($sale, $value)) {
                                return;
                            }

                            $message = app(SaleDocumentChecklist::class)->validationMessage($sale, $value);

                            if (is_string($message)) {
                                $fail($message);
                            }
                        };
                    }),
                Callout::make(fn (Get $get, ?Sale $record): string => self::checklistHeading($get, $record))
                    ->description(fn (Get $get, ?Sale $record): HtmlString|string => self::checklistDescription($get, $record))
                    ->warning()
                    ->visible(fn (Get $get, ?Sale $record): bool => self::checklistHasGaps($get, $record))
                    ->columnSpanFull(),
                TextInput::make('street_address')
                    ->required()
                    ->maxLength(255),
                TextInput::make('city')
                    ->required()
                    ->maxLength(255),
                Select::make('state')
                    ->options(UsState::class)
                    ->searchable()
                    ->required(),
                TextInput::make('postal_code')
                    ->required()
                    ->maxLength(10),
                TextInput::make('price')
                    ->required()
                    ->numeric()
                    ->minValue(0.01)
                    ->prefix('$')
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, Get $get): void {
                        self::updateCalculatedCommissions($set, $get);
                    }),
                TextInput::make('commission_percentage')
                    ->label('Commission %')
                    ->required()
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(6)
                    ->step(0.1)
                    ->rules(['decimal:0,1'])
                    ->suffix('%')
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, Get $get): void {
                        self::updateCalculatedCommissions($set, $get);
                    }),
                TextInput::make('gross_commission')
                    ->label('Gross commission')
                    ->prefix('$')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false),
                TextInput::make('brokerage_fee')
                    ->label('Brokerage fee')
                    ->prefix('$')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false),
                DatePicker::make('closed_at')
                    ->required(fn (Get $get): bool => self::isClosedStatus($get('sale_status_id'))),
                DatePicker::make('contracted_at')
                    ->label('Contract date')
                    ->helperText('Optional on a draft. The office milestone template is applied the first time a pending sale gets a contract date.'),
                DatePicker::make('expected_close_at')
                    ->label('Expected close')
                    ->helperText('Milestone dates are calculated from the contract date and this date. A step anchored to the close stays undated until it is set.'),
                Repeater::make('agentAssignments')
                    ->label('Agents')
                    ->relationship()
                    ->schema([
                        Select::make('user_id')
                            ->label('Agent')
                            ->relationship(
                                'user',
                                'name',
                                function (Builder $query, Get $get): Builder {
                                    $user = auth()->user();
                                    $leadId = $get('../../lead_id');
                                    $locationId = null;

                                    if ($user instanceof User && ! $user->seesAllOffices()) {
                                        $locationId = $user->location_id;
                                    } elseif (filled($leadId)) {
                                        $locationId = Lead::query()->whereKey($leadId)->value('location_id');
                                    }

                                    if (! is_numeric($locationId)) {
                                        return $query->whereRaw('0 = 1');
                                    }

                                    return $query->assignableForOffice((int) $locationId);
                                },
                            )
                            ->searchable()
                            ->preload()
                            ->required()
                            ->distinct()
                            ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                        TextInput::make('commission_percent')
                            ->label('Split %')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->maxValue(100)
                            ->step(1)
                            ->suffix('%')
                            ->default(100)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Set $set, Get $get): void {
                                $set(
                                    'net_commission',
                                    SaleUser::netCommissionFor(
                                        Sale::remainingCommissionFor(
                                            $get('../../gross_commission'),
                                            $get('../../brokerage_fee'),
                                        ),
                                        $get('commission_percent'),
                                    ),
                                );
                            }),
                        TextInput::make('net_commission')
                            ->label('Net commission')
                            ->prefix('$')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false),
                    ])
                    ->minItems(1)
                    ->defaultItems(1)
                    ->columns(3)
                    ->required()
                    ->helperText('Agent splits must add up to 100%.')
                    ->rule(function (): Closure {
                        return function (string $attribute, mixed $value, Closure $fail): void {
                            $total = collect(is_array($value) ? $value : [])
                                ->sum(fn (mixed $item): int => (int) (is_array($item) ? ($item['commission_percent'] ?? 0) : 0));

                            if ($total !== 100) {
                                $fail("Agent commission splits must add up to 100%. Currently {$total}%.");
                            }
                        };
                    }),
            ]);
    }

    private static function isClosedStatus(mixed $statusId): bool
    {
        if (! filled($statusId)) {
            return false;
        }

        return SaleStatus::query()
            ->whereKey($statusId)
            ->where('slug', 'closed')
            ->exists();
    }

    private static function statusIsUnchanged(Sale $sale, mixed $statusId): bool
    {
        if (! $sale->exists) {
            return false;
        }

        $originalStatusId = $sale->getOriginal('sale_status_id');

        return is_numeric($originalStatusId)
            && is_numeric($statusId)
            && (int) $originalStatusId === (int) $statusId;
    }

    private static function checklistHeading(Get $get, ?Sale $record): string
    {
        if (self::checklistState($get, $record)['missingRequired']->isNotEmpty()) {
            return 'Required documents missing';
        }

        return 'Recommended documents';
    }

    private static function checklistDescription(Get $get, ?Sale $record): HtmlString|string
    {
        $lines = self::checklistState($get, $record)['lines'];

        if ($lines === []) {
            return '';
        }

        $items = collect($lines)
            ->map(fn (string $line): string => '<li>'.e($line).'</li>')
            ->implode('');

        return new HtmlString(
            '<p class="mb-2">Tag uploads on the Documents tab with these checklist items.</p><ul class="list-disc ps-5">'.$items.'</ul>',
        );
    }

    private static function checklistHasGaps(Get $get, ?Sale $record): bool
    {
        $state = self::checklistState($get, $record);

        return $state['missingRequired']->isNotEmpty()
            || $state['missingOptional']->isNotEmpty();
    }

    /**
     * @return array{missingRequired: Collection<int, SaleDocumentChecklistItem>, missingOptional: Collection<int, SaleDocumentChecklistItem>, lines: list<string>}
     */
    private static function checklistState(Get $get, ?Sale $record): array
    {
        $sale = $record instanceof Sale ? $record : new Sale;

        return app(SaleDocumentChecklist::class)->gaps($sale, $get('sale_status_id'));
    }

    private static function updateCalculatedCommissions(Set $set, Get $get): void
    {
        $price = $get('price');

        if (! is_numeric($price) || (float) $price <= 0) {
            $set('gross_commission', null);
            $set('brokerage_fee', null);

            foreach (array_keys($get('agentAssignments') ?? []) as $key) {
                $set("agentAssignments.{$key}.net_commission", null);
            }

            return;
        }

        $grossCommission = Sale::grossCommissionFor(
            $price,
            $get('commission_percentage'),
        );
        $brokerageFee = Sale::brokerageFeeFor($grossCommission);

        $set('gross_commission', $grossCommission);
        $set('brokerage_fee', $brokerageFee);

        foreach ($get('agentAssignments') ?? [] as $key => $assignment) {
            $set(
                "agentAssignments.{$key}.net_commission",
                SaleUser::netCommissionFor(
                    Sale::remainingCommissionFor($grossCommission, $brokerageFee),
                    is_array($assignment) ? ($assignment['commission_percent'] ?? null) : null,
                ),
            );
        }
    }
}
