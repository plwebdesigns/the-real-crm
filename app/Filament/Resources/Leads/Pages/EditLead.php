<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

class EditLead extends EditRecord
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createRelatedLead')
                ->label('Create related lead')
                ->url(fn (): string => LeadResource::getUrl('create', [
                    'related' => $this->getRecord()->id,
                ], isAbsolute: false)),
            RestoreAction::make(),
            ForceDeleteAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = auth()->user();

        if ($user instanceof User && ! $user->seesAllOffices()) {
            unset($data['location_id']);
        }

        return $data;
    }
}
