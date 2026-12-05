<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Schemas\LeadForm;
use App\Models\Lead;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Url;

class CreateLead extends CreateRecord
{
    protected static string $resource = LeadResource::class;

    #[Url]
    public int|string|null $related = null;

    protected function afterFill(): void
    {
        $related = $this->visibleRelatedLead();

        if (! $related instanceof Lead) {
            return;
        }

        $this->form->fill([
            'first_name' => $related->first_name,
            'last_name' => $related->last_name,
            'email' => $related->email,
            'phone' => $related->phone,
            'lead_source_id' => $related->lead_source_id,
            'location_id' => $related->location_id,
            'type' => $related->relatedType(),
            'agents' => LeadForm::assignableAgentIds(
                $related->location_id,
                $related->agents()->allRelatedIds(),
            ),
        ]);
    }

    /**
     * The lead named by `related`, when this user may already view it.
     * A missing or hidden lead leaves the create form blank.
     */
    private function visibleRelatedLead(): ?Lead
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $related = Lead::query()->visibleTo($user)->find($this->related);

        if (! $related instanceof Lead || ! $user->can('view', $related)) {
            return null;
        }

        return $related;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();

        if ($user instanceof User && ! $user->seesAllOffices()) {
            $data['location_id'] = $user->location_id;
        }

        return $data;
    }
}
