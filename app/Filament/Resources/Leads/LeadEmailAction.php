<?php

namespace App\Filament\Resources\Leads;

use App\Filament\Resources\Leads\Schemas\LeadEmailForm;
use App\Models\Lead;
use App\Models\User;
use App\Support\SendLeadEmail;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class LeadEmailAction
{
    public static function make(): Action
    {
        return Action::make('sendEmail')
            ->label('Email')
            ->icon(Heroicon::OutlinedEnvelope)
            ->modalHeading('Email lead')
            ->modalSubmitActionLabel('Send')
            ->successNotificationTitle(function (): string {
                if (app(SendLeadEmail::class)->logsLocally()) {
                    return 'Email logged. Nothing was delivered.';
                }

                return 'Email queued.';
            })
            ->authorize(function (Lead $record): bool {
                $user = auth()->user();

                return $user instanceof User && $user->can('sendEmail', $record);
            })
            ->modalDescription(function (Lead $record): ?string {
                $sender = app(SendLeadEmail::class);

                return $sender->refusalReason($record) ?? $sender->inboundWarning();
            })
            ->modalSubmitAction(function (Action $action, Lead $record): Action|false {
                if (app(SendLeadEmail::class)->refusalReason($record) !== null) {
                    return false;
                }

                return $action;
            })
            ->schema(fn (Lead $record): array => LeadEmailForm::components($record))
            ->action(function (Lead $record, array $data, Action $action): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    return;
                }

                try {
                    app(SendLeadEmail::class)->send(
                        $record,
                        $user,
                        (string) ($data['subject'] ?? ''),
                        (string) ($data['body'] ?? ''),
                        is_array($data['complete_task_ids'] ?? null) ? $data['complete_task_ids'] : [],
                    );
                } catch (ValidationException $exception) {
                    $message = $exception->errors()['subject'][0]
                        ?? $exception->errors()['body'][0]
                        ?? 'This email could not be sent.';

                    Notification::make()
                        ->title($message)
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                $action->success();
            });
    }
}
