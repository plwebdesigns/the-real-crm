<?php

namespace App\Filament\Resources\MilestoneTemplates\Pages;

use App\Filament\Resources\MilestoneTemplates\MilestoneTemplateResource;
use App\Filament\Resources\MilestoneTemplates\Schemas\MilestoneTemplateForm;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditMilestoneTemplate extends EditRecord
{
    protected static string $resource = MilestoneTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = MilestoneTemplateForm::normalize($data);
        $user = auth()->user();

        if ($user instanceof User && ! $user->seesAllOffices()) {
            unset($data['location_id']);
        }

        return $data;
    }
}
