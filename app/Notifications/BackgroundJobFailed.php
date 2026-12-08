<?php

namespace App\Notifications;

use App\Filament\Pages\SystemStatus;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\Notification;

class BackgroundJobFailed extends Notification
{
    public function __construct(
        public string $jobClass,
        public string $queue,
        public int $skipped,
        public CarbonInterface $failedAt,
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
            ->title('Background job failed')
            ->body($this->summary())
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->actions([
                Action::make('view')
                    ->label('System status')
                    ->url(SystemStatus::getUrl(panel: 'app')),
            ])
            ->danger()
            ->getDatabaseMessage();
    }

    public function summary(): string
    {
        $name = class_basename($this->jobClass);
        $time = $this->failedAt->copy()->timezone('America/New_York')->format('M j, Y g:i A T');
        $text = "{$name} failed on the {$this->queue} queue at {$time}";

        if ($this->skipped > 0) {
            $text .= ", and {$this->skipped} more";
        }

        return $text.'.';
    }
}
