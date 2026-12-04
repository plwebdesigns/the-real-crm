<?php

namespace App\Filament\Resources\IntakeEndpoints\Pages;

use App\Filament\Resources\IntakeEndpoints\IntakeEndpointResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIntakeEndpoints extends ListRecords
{
    protected static string $resource = IntakeEndpointResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
