<?php

namespace App\Notifications;

use App\Enums\LeadImportStatus;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Models\LeadImport;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\Notification;

class LeadImportFinished extends Notification
{
    public function __construct(public LeadImport $import) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $failed = $this->import->status === LeadImportStatus::Failed;

        return FilamentNotification::make()
            ->title($failed ? 'Lead import failed' : 'Lead import finished')
            ->body($this->body())
            ->icon($failed ? Heroicon::OutlinedExclamationTriangle : Heroicon::OutlinedArrowUpTray)
            ->actions([
                Action::make('view')
                    ->label('View import')
                    ->url(LeadImportResource::getUrl('view', ['record' => $this->import], panel: 'app')),
            ])
            ->{$failed ? 'danger' : 'success'}()
            ->getDatabaseMessage();
    }

    private function body(): string
    {
        $import = $this->import;
        $text = "{$import->created_count} created, {$import->updated_count} updated, {$import->skipped_count} skipped, {$import->failed_count} failed.";
        $options = $import->options ?? [];

        if (($options['round_robin_unassigned'] ?? false) === true) {
            $text .= ' No eligible agent was available for round-robin, so new leads were left unassigned.';
        }

        if (is_string($import->error_message) && $import->error_message !== '') {
            $text .= ' '.$import->error_message;
        }

        return $text;
    }
}
