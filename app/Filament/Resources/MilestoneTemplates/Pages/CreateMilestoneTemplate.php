<?php

namespace App\Filament\Resources\MilestoneTemplates\Pages;

use App\Filament\Resources\MilestoneTemplates\MilestoneTemplateResource;
use App\Filament\Resources\MilestoneTemplates\Schemas\MilestoneTemplateForm;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;

class CreateMilestoneTemplate extends CreateRecord
{
    protected static string $resource = MilestoneTemplateResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = MilestoneTemplateForm::normalize($data);
        $user = auth()->user();

        if ($user instanceof User && ! $user->seesAllOffices()) {
            $data['location_id'] = $user->location_id;
        }

        return $data;
    }
}
