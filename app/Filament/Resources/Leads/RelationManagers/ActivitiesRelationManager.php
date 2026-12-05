<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Filament\Resources\Leads\Schemas\LeadActivityForm;
use App\Filament\TruncatedTextColumn;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ActivitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    public function mount(): void
    {
        abort_unless(
            static::canViewForRecord($this->getOwnerRecord(), $this->pageClass ?? static::class),
            403,
        );

        parent::mount();
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! $ownerRecord instanceof Lead) {
            return false;
        }

        $user = auth()->user();

        if (! $user instanceof User || ! $user->can('update', $ownerRecord)) {
            return false;
        }

        return parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function form(Schema $schema): Schema
    {
        return LeadActivityForm::configure($schema);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->columns([
                TextColumn::make('happened_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('type')
                    ->badge(),
                TextColumn::make('direction')
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('meta.subject')
                    ->label('Subject')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('user.name')
                    ->label('User'),
                TruncatedTextColumn::make(
                    'body',
                    function (LeadActivity $record): string {
                        $label = $record->type->getLabel();

                        return is_string($label) && $label !== '' ? $label : 'Activity';
                    },
                ),
            ])
            ->defaultSort('happened_at', 'desc')
            ->headerActions([
                CreateAction::make()
                    ->mutateDataUsing(function (array $data): array {
                        $data['user_id'] = auth()->id();

                        return $data;
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    protected function getCreateAuthorizationResponse(): Response
    {
        $ownerRecord = $this->getOwnerRecord();

        if (! $ownerRecord instanceof Lead) {
            return Response::deny();
        }

        $user = auth()->user();

        if (! $user instanceof User || ! $user->can('update', $ownerRecord)) {
            return Response::deny();
        }

        return parent::getCreateAuthorizationResponse();
    }
}
