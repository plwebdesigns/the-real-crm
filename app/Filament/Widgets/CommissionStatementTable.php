<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Widgets\Concerns\AppliesAnalyticsLocationFilter;
use App\Mail\CommissionStatementMail;
use App\Models\Sale;
use App\Models\SaleUser;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\CommissionStatementBuilder;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CommissionStatementTable extends TableWidget
{
    use AppliesAnalyticsLocationFilter;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn (): string => $this->heading())
            ->description(fn (): ?string => $this->description())
            ->query($this->statementQuery())
            ->columns([
                TextColumn::make('sale.closed_at')
                    ->label('Closed')
                    ->date()
                    ->sortable(),
                TextColumn::make('sale.street_address')
                    ->label('Address')
                    ->searchable()
                    ->url(fn (SaleUser $record): ?string => $record->sale instanceof Sale
                        ? SaleResource::getUrl('edit', ['record' => $record->sale], isAbsolute: false)
                        : null),
                TextColumn::make('sale.city')
                    ->toggleable(),
                TextColumn::make('sale.state')
                    ->toggleable(),
                TextColumn::make('sale.sale_type')
                    ->label('Type')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('sale.price')
                    ->label('Price')
                    ->money('USD')
                    ->sortable(),
                TextColumn::make('commission_percent')
                    ->label('Split %')
                    ->suffix('%')
                    ->sortable(),
                TextColumn::make('gross_share')
                    ->label('Gross')
                    ->money('USD')
                    ->state(fn (SaleUser $record): string => $record->grossCommissionShare()),
                TextColumn::make('fee_share')
                    ->label('Fee')
                    ->money('USD')
                    ->state(fn (SaleUser $record): string => $record->brokerageFeeShare()),
                TextColumn::make('net_commission')
                    ->label('Net')
                    ->money('USD')
                    ->sortable(),
            ])
            ->headerActions([
                Action::make('export')
                    ->label('Download CSV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (): bool => $this->selectedAgent() instanceof User)
                    ->action(fn (): StreamedResponse => $this->exportCsv()),
                Action::make('email')
                    ->label('Email statement')
                    ->icon(Heroicon::OutlinedEnvelope)
                    ->visible(function (): bool {
                        $viewer = auth()->user();

                        return $viewer instanceof User
                            && $viewer->canAdminister()
                            && $this->selectedAgent() instanceof User;
                    })
                    ->requiresConfirmation()
                    ->modalHeading('Email commission statement')
                    ->modalDescription(fn (): string => $this->emailConfirmationDescription())
                    ->action(function (): void {
                        $this->emailStatement();
                    }),
            ])
            ->emptyStateHeading(fn (): string => $this->emptyStateHeading())
            ->emptyStateDescription(fn (): ?string => $this->emptyStateDescription())
            ->emptyStateIcon(fn (): Heroicon => $this->isWaitingForAgentSelection()
                ? Heroicon::OutlinedUser
                : Heroicon::OutlinedBanknotes)
            ->paginated([10, 25, 50]);
    }

    private function heading(): string
    {
        $agent = $this->selectedAgent();

        if (! $agent instanceof User) {
            return 'Commission statement';
        }

        return "Commission statement · {$agent->name}";
    }

    private function emptyStateHeading(): string
    {
        if ($this->isWaitingForAgentSelection()) {
            return 'Select an agent to view their commission statement';
        }

        return 'No closed sales';
    }

    private function emptyStateDescription(): ?string
    {
        if ($this->isWaitingForAgentSelection()) {
            return null;
        }

        return 'Closed sales in this period will show up here.';
    }

    private function isWaitingForAgentSelection(): bool
    {
        $agentId = is_array($this->pageFilters) ? ($this->pageFilters['agent_id'] ?? null) : null;

        return ! $this->selectedAgent() instanceof User && ! is_numeric($agentId);
    }

    private function description(): ?string
    {
        $period = $this->selectedPeriod();

        return $period->label().' · '.$period->description();
    }

    /**
     * @return Builder<SaleUser>
     */
    private function statementQuery(): Builder
    {
        $viewer = auth()->user();
        $agent = $this->selectedAgent();

        if (! $viewer instanceof User || ! $agent instanceof User) {
            return SaleUser::query()->whereRaw('0 = 1');
        }

        return app(CommissionStatementBuilder::class)->query(
            $viewer,
            $agent,
            $this->selectedPeriod(),
            $this->selectedLocationId(),
        );
    }

    private function exportCsv(): StreamedResponse
    {
        $viewer = auth()->user();
        $agent = $this->selectedAgent();

        abort_unless($viewer instanceof User && $agent instanceof User, 403);

        $builder = app(CommissionStatementBuilder::class);
        $period = $this->selectedPeriod();
        $lines = $builder->lines($viewer, $agent, $period, $this->selectedLocationId());

        app(AuditLogger::class)->export(
            'commission_statement',
            $lines->count(),
            [
                'period' => $period->value,
                'agent_id' => $agent->id,
                'location_id' => $this->selectedLocationId(),
            ],
            $agent,
            $agent->location_id,
        );

        return $builder->downloadCsv($agent, $period, $lines);
    }

    private function emailStatement(): void
    {
        $viewer = auth()->user();
        $agent = $this->selectedAgent();

        abort_unless($viewer instanceof User && $viewer->canAdminister() && $agent instanceof User, 403);

        $builder = app(CommissionStatementBuilder::class);
        $period = $this->selectedPeriod();
        $lines = $builder->lines($viewer, $agent, $period, $this->selectedLocationId());
        $totals = $builder->totals($lines);

        app(AuditLogger::class)->export(
            'commission_statement_email',
            $lines->count(),
            [
                'period' => $period->value,
                'agent_id' => $agent->id,
                'location_id' => $this->selectedLocationId(),
            ],
            $agent,
            $agent->location_id,
        );

        Mail::to($agent)->queue(new CommissionStatementMail(
            agent: $agent,
            period: $period,
            saleCount: $lines->count(),
            totals: $totals,
            csvContents: $builder->csvContents($lines),
            csvFilename: $builder->csvFilename($agent, $period),
        ));

        Notification::make()
            ->title("Statement queued for {$agent->email}")
            ->success()
            ->send();
    }

    private function emailConfirmationDescription(): string
    {
        $agent = $this->selectedAgent();

        if (! $agent instanceof User) {
            return 'Select an agent before emailing a statement.';
        }

        return "Send {$agent->name}'s {$this->selectedPeriod()->label()} statement to {$agent->email}?";
    }

    private function selectedAgent(): ?User
    {
        $viewer = auth()->user();

        if (! $viewer instanceof User) {
            return null;
        }

        $agentId = is_array($this->pageFilters) ? ($this->pageFilters['agent_id'] ?? null) : null;

        return app(CommissionStatementBuilder::class)->agentForStatement($viewer, $agentId);
    }
}
