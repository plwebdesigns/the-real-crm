<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Resources\Leads\LeadFilters;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Models\LeadStatus;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class LeadBoard extends Page
{
    use HasFiltersForm;

    protected static string $resource = LeadResource::class;

    protected static ?string $title = 'Lead board';

    protected string $view = 'filament.resources.leads.pages.lead-board';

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

    public function persistsFiltersInSession(): bool
    {
        return false;
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components(LeadFilters::formComponents());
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
     * @return Builder<Lead>
     */
    protected function boardQuery(): Builder
    {
        $query = LeadResource::getEloquentQuery();

        return LeadFilters::apply($query, $this->filters);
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

        unset($this->leadsByStatus);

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
