<?php

namespace App\Filament\Resources\ActionPlans\Pages;

use App\Filament\Resources\ActionPlans\ActionPlanResource;
use App\Filament\Resources\ActionPlans\Schemas\ActionPlanForm;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditActionPlan extends EditRecord
{
    protected static string $resource = ActionPlanResource::class;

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
        $data = ActionPlanForm::normalizePlan($data);
        $user = auth()->user();

        if ($user instanceof User && ! $user->seesAllOffices()) {
            unset($data['location_id']);
        }

        return $data;
    }
}
