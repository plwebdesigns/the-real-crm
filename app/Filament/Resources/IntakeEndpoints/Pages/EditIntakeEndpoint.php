<?php

namespace App\Filament\Resources\IntakeEndpoints\Pages;

use App\Filament\Resources\IntakeEndpoints\IntakeEndpointResource;
use App\Models\IntakeEndpoint;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditIntakeEndpoint extends EditRecord
{
    protected static string $resource = IntakeEndpointResource::class;

    public ?string $revealedSecret = null;

    /**
     * @var list<int|string>
     */
    protected array $agentIds = [];

    /**
     * @var list<int|string>
     */
    protected array $pausedAgentIds = [];

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $secret = session()->pull('intake_endpoint_secret.'.$this->getRecord()->getKey());
        $this->revealedSecret = is_string($secret) ? $secret : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('rotateSecret')
                ->label('Rotate secret')
                ->requiresConfirmation()
                ->modalDescription('The current secret stops working immediately.')
                ->visible(function (): bool {
                    $user = auth()->user();

                    return $user instanceof User && $user->can('update', $this->getRecord());
                })
                ->action(function (): void {
                    $record = $this->getRecord();

                    if ($record instanceof IntakeEndpoint) {
                        $this->revealedSecret = $record->rotateSecret();
                    }
                }),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if ($record instanceof IntakeEndpoint) {
            $record->loadMissing('routingPool.agents');
            $agents = $record->routingPool?->agents;
            $data['agent_ids'] = $agents?->modelKeys() ?? [];
            $data['paused_agent_ids'] = $agents?->where('routing_paused', true)->modelKeys() ?? [];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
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

    protected function afterSave(): void
    {
        $record = $this->getRecord();

        if ($record instanceof IntakeEndpoint) {
            $record->syncRoutingPool($this->agentIds, $this->pausedAgentIds);
        }
    }
}
