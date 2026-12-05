<?php

namespace App\Filament\Resources\LeadImports\Pages;

use App\Filament\Pages\ImportLeads;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Models\Lead;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListLeadImports extends ListRecords
{
    protected static string $resource = LeadImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import')
                ->label('New import')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->url(ImportLeads::getUrl(isAbsolute: false))
                ->visible(fn (): bool => auth()->user()?->can('import', Lead::class) ?? false),
        ];
    }
}
