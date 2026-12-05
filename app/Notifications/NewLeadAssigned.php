<?php

namespace App\Notifications;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class NewLeadAssigned extends Notification implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Lead $lead,
        public bool $unassigned = false,
        public bool $repeat = false,
        public bool $trashed = false,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable instanceof User && $notifiable->receives_task_reminder_emails) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->title($this->title())
            ->body($this->body())
            ->icon(Heroicon::OutlinedInboxArrowDown)
            ->actions([
                Action::make('view')
                    ->label('View lead')
                    ->url($this->leadUrl()),
            ])
            ->getDatabaseMessage();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->markdown('mail.new-lead-assigned', [
                'title' => $this->title(),
                'body' => $this->body(),
                'leadName' => $this->lead->full_name,
                'url' => $this->leadUrl(),
            ]);
    }

    private function title(): string
    {
        $name = $this->lead->full_name;

        if ($this->trashed) {
            return "Deleted lead sent another inquiry: {$name}";
        }

        if ($this->unassigned) {
            return "New lead needs an agent: {$name}";
        }

        if ($this->repeat) {
            return "Repeat inquiry from {$name}";
        }

        return "New lead assigned: {$name}";
    }

    private function body(): string
    {
        $name = $this->lead->full_name;

        if ($this->trashed) {
            return "{$name} is in the trash. Restore the lead to keep working it. A new lead was not created.";
        }

        if ($this->unassigned) {
            return "{$name} arrived and nobody in the routing pool is available.";
        }

        if ($this->repeat) {
            return "{$name} sent another inquiry. A follow-up call is due in 5 minutes.";
        }

        return "Call {$name}. A follow-up call is due in 5 minutes.";
    }

    private function leadUrl(): string
    {
        return LeadResource::getUrl('edit', ['record' => $this->lead], panel: 'app');
    }
}
