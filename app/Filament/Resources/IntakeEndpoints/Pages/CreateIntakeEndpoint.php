<?php

namespace App\Filament\Resources\IntakeEndpoints\Pages;

use App\Filament\Resources\IntakeEndpoints\IntakeEndpointResource;
use App\Models\IntakeEndpoint;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateIntakeEndpoint extends CreateRecord
{
    protected static string $resource = IntakeEndpointResource::class;

    public ?string $plainSecret = null;

    /**
     * @var list<int|string>
     */
    protected array $agentIds = [];

    /**
     * @var list<int|string>
     */
    protected array $pausedAgentIds = [];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->agentIds = is_array($data['agent_ids'] ?? null) ? $data['agent_ids'] : [];
        $this->pausedAgentIds = is_array($data['paused_agent_ids'] ?? null) ? $data['paused_agent_ids'] : [];

        unset($data['agent_ids'], $data['paused_agent_ids'], $data['revealed_secret'], $data['intake_url']);

        $user = auth()->user();

        if ($user instanceof User && ! $user->seesAllOffices()) {
            $data['location_id'] = $user->location_id;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $this->plainSecret = IntakeEndpoint::generateSecret();

        $record = new IntakeEndpoint;
        $record->fill($data);
        $record->issueSecret($this->plainSecret);
        $record->save();

        return $record;
    }

    protected function afterCreate(): void
    {
        $record = $this->getRecord();

        if (! $record instanceof IntakeEndpoint || $this->plainSecret === null) {
            return;
        }

        session()->put('intake_endpoint_secret.'.$record->getKey(), $this->plainSecret);
        $record->syncRoutingPool($this->agentIds, $this->pausedAgentIds);

        Notification::make()
            ->title('Copy the intake secret')
            ->body($this->plainSecret)
            ->persistent()
            ->success()
            ->send();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
