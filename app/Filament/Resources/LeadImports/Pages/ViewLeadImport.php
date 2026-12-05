<?php

namespace App\Filament\Resources\LeadImports\Pages;

use App\Enums\LeadImportStatus;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Models\LeadImport;
use App\Support\LeadImportUndo;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewLeadImport extends ViewRecord
{
    protected static string $resource = LeadImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('errors')
                ->label('Download error report')
                ->url(fn (): string => route('filament.app.lead-imports.errors', $this->getRecord()))
                ->visible(fn (): bool => $this->getRecord() instanceof LeadImport
                    && $this->getRecord()->status !== LeadImportStatus::Draft),
            Action::make('undo')
                ->label('Undo')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('Created leads are moved to the trash unless they now have a sale. Updated fields go back unless someone changed them again. This cannot be redone.')
                ->visible(fn (): bool => $this->getRecord() instanceof LeadImport
                    && (auth()->user()?->can('undo', $this->getRecord()) ?? false))
                ->action(function (): void {
                    $record = $this->getRecord();

                    if ($record instanceof LeadImport) {
                        app(LeadImportUndo::class)->undo($record);
                    }

                    Notification::make()->title('Import undone.')->success()->send();
                }),
        ];
    }
}
