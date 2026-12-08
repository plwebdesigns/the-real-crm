<?php

namespace App\Notifications\Mfa;

use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MfaVerificationLocked extends Notification
{
    public function __construct(
        public string $accountName,
        public string $lockedUntil,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Multi-factor verification locked')
            ->line($this->message());
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->title('Multi-factor verification locked')
            ->body($this->message())
            ->danger()
            ->getDatabaseMessage();
    }

    private function message(): string
    {
        return "{$this->accountName}'s sign-in codes are locked until {$this->lockedUntil}. Ask an office manager or broker to unlock the account.";
    }
}
