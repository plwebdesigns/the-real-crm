<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Models\Lead;
use App\Models\Sale;
use App\Models\User;
use App\Support\FreeText;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class ShowingsRelationManager extends RelationManager
{
    protected static string $relationship = 'showings';

    protected static ?string $title = 'Showings';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                DateTimePicker::make('starts_at')
                    ->label('When')
                    ->seconds(false)
                    ->required(),
                Select::make('sale_id')
                    ->label('Sale')
                    ->options(function (): array {
                        $lead = $this->getOwnerRecord();

                        if (! $lead instanceof Lead) {
                            return [];
                        }

                        $sale = $lead->sale;

                        if (! $sale instanceof Sale) {
                            return [];
                        }

                        return [$sale->id => $sale->formattedAddress()];
                    })
                    ->placeholder('Lead only'),
                TextInput::make('address')
                    ->maxLength(255)
                    ->helperText('Leave blank to use the sale address, or the lead property location.'),
                Textarea::make('notes')
                    ->rows(3)
                    ->maxLength(FreeText::MAX_LENGTH),
                Select::make('user_id')
                    ->label('Assignee')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => (bool) auth()->user()?->canAdminister())
                    ->required(fn (): bool => (bool) auth()->user()?->canAdminister()),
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
                TextColumn::make('starts_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('address')
                    ->placeholder('—'),
                TextColumn::make('user.name')
                    ->label('Assignee'),
                TextColumn::make('notes')
                    ->limit(40)
                    ->placeholder('—'),
            ])
            ->defaultSort('starts_at')
            ->emptyStateHeading('No showings')
            ->emptyStateDescription('Log a showing and it shows up on Today and the calendar.')
            ->headerActions([
                CreateAction::make()
                    ->label('Log showing')
                    ->authorize(fn (): bool => self::userCan($this->getOwnerRecord(), 'update'))
                    ->mutateDataUsing(function (array $data): array {
                        $actor = auth()->user();

                        if ($actor instanceof User && (! $actor->canAdminister() || blank($data['user_id'] ?? null))) {
                            $data['user_id'] = $actor->id;
                        }

                        if (blank($data['sale_id'] ?? null)) {
                            $data['sale_id'] = null;
                        }

                        return $data;
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->authorize(fn (): bool => self::userCan($this->getOwnerRecord(), 'update')),
                DeleteAction::make()
                    ->authorize(fn (): bool => self::userCan($this->getOwnerRecord(), 'update')),
            ]);
    }

    private static function userCan(Model $ownerRecord, string $ability): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $ownerRecord instanceof Lead
            && $user->can($ability, $ownerRecord);
    }
}
