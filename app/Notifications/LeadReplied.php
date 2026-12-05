<?php

namespace App\Notifications;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Models\LeadActivity;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class LeadReplied extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Lead $lead,
        public LeadActivity $activity,
    ) {}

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
        return FilamentNotification::make()
            ->title($this->lead->full_name.' replied')
            ->body($this->body())
            ->icon(Heroicon::OutlinedEnvelope)
            ->actions([
                Action::make('view')
                    ->label('View lead')
                    ->url(LeadResource::getUrl('edit', ['record' => $this->lead])),
            ])
            ->getDatabaseMessage();
    }

    private function body(): string
    {
        $subject = $this->activity->meta['subject'] ?? null;
        $text = is_string($subject) && $subject !== ''
            ? $subject
            : 'Open the lead to read the reply.';

        if ($this->lead->trashed()) {
            return $text.' This lead is in the trash. An office manager can restore it. The reply is on the lead and the lead was not restored.';
        }

        return $text.' You can mark an open email task complete if this reply finishes it.';
    }
}
