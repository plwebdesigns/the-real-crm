<?php

namespace App\Filament\Resources\ActionPlans\Pages;

use App\Filament\Resources\ActionPlans\ActionPlanResource;
use App\Filament\Resources\ActionPlans\Schemas\ActionPlanForm;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;

class CreateActionPlan extends CreateRecord
{
    protected static string $resource = ActionPlanResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = ActionPlanForm::normalizePlan($data);
        $user = auth()->user();

        if ($user instanceof User && ! $user->seesAllOffices()) {
            $data['location_id'] = $user->location_id;
        }

        return $data;
    }
}
