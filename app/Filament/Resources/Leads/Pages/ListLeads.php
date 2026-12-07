<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Pages\ImportLeads;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\Concerns\InteractsWithSavedLists;
use App\Models\Lead;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ListLeads extends ListRecords
{
    use InteractsWithSavedLists;

    protected static string $resource = LeadResource::class;

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession();
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->savedListHeaderActions(),
            Action::make('import')
                ->label('Import')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->url(ImportLeads::getUrl(isAbsolute: false))
                ->visible(fn (): bool => auth()->user()?->can('import', Lead::class) ?? false),
            Action::make('board')
                ->label('Board view')
                ->icon(Heroicon::OutlinedViewColumns)
                ->url(LeadResource::getUrl('board', isAbsolute: false)),
            CreateAction::make(),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make(),
            'working' => Tab::make()
                ->modifyQueryUsing(
                    fn (Builder $query): Builder => $query->working(),
                ),
            'stale' => Tab::make()
                ->modifyQueryUsing(
                    fn (Builder $query): Builder => $query->staleWorking(),
                ),
            'lost' => Tab::make()
                ->modifyQueryUsing(
                    fn (Builder $query): Builder => $query->lost(),
                ),
            'closed' => Tab::make('With closed sale')
                ->modifyQueryUsing(
                    fn (Builder $query): Builder => $query->closed(),
                ),
        ];
    }
}
