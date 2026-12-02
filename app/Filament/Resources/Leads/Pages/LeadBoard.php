<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;

class LeadBoard extends Page
{
    protected static string $resource = LeadResource::class;

    protected static ?string $title = 'Lead board';

    protected string $view = 'filament.resources.leads.pages.lead-board';

    #[Url]
    public ?int $locationId = null;

    public function mount(): void
    {
        $user = auth()->user();

        if ($user instanceof User && ! $user->is_super_admin) {
            $this->locationId = null;
        }
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('list')
                ->label('List view')
                ->icon(Heroicon::OutlinedQueueList)
                ->url(LeadResource::getUrl('index', isAbsolute: false)),
            Action::make('create')
                ->label('New lead')
                ->icon(Heroicon::OutlinedPlus)
                ->url(LeadResource::getUrl('create', isAbsolute: false)),
        ];
    }

    /**
     * @return Collection<int, LeadStatus>
     */
    public function getStatusesProperty(): Collection
    {
        $pipeline = ['new', 'contacted', 'qualified', 'lost', 'converted'];

        return LeadStatus::query()
            ->orderBy('name')
            ->get()
            ->sortBy(function (LeadStatus $status) use ($pipeline): int {
                $position = array_search($status->slug, $pipeline, true);

                return $position === false ? 1_000 : $position;
            })
            ->values();
    }

    /**
     * @return Collection<int|string, EloquentCollection<int, Lead>>
     */
    public function getLeadsByStatusProperty(): Collection
    {
        return $this->boardQuery()
            ->with(['source', 'agents', 'status', 'office'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('lead_status_id');
    }

    /**
     * @return Collection<int, Location>
     */
    public function getLocationsProperty(): Collection
    {
        return Location::query()
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Builder<Lead>
     */
    protected function boardQuery(): Builder
    {
        $query = LeadResource::getEloquentQuery();
        $user = auth()->user();

        if ($user instanceof User && $user->is_super_admin && $this->locationId !== null) {
            $query->where('location_id', $this->locationId);
        }

        return $query;
    }

    public function moveLead(int|string $leadId, int|string $statusId): void
    {
        $lead = $this->boardQuery()->whereKey($leadId)->firstOrFail();

        Gate::authorize('update', $lead);

        $status = LeadStatus::query()->whereKey($statusId)->firstOrFail();

        if ($lead->lead_status_id === $status->id) {
            return;
        }

        $lead->update([
            'lead_status_id' => $status->id,
        ]);

        Notification::make()
            ->title("Moved {$lead->full_name} to {$status->name}")
            ->success()
            ->send();
    }

    public function editUrl(Lead $lead): string
    {
        return LeadResource::getUrl('edit', ['record' => $lead], isAbsolute: false);
    }
}
