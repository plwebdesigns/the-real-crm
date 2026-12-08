<?php

namespace App\Filament\Pages;

use App\Mail\OpsTestMail;
use App\Models\FailedJob;
use App\Models\User;
use App\Support\Ops\HealthReport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use UnitEnum;

class SystemStatus extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'System status';

    protected static ?string $title = 'System status';

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->seesAllOffices();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.pages.system-status'),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Failed jobs')
            ->description('Retry sends the job back to the queue. This page does not delete failed jobs.')
            ->query(fn (): Builder => FailedJob::query()->orderByDesc('failed_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('job_class')
                    ->label('Job')
                    ->state(fn (FailedJob $record): string => $record->jobClass()),
                TextColumn::make('queue')->label('Queue'),
                TextColumn::make('failed_at')
                    ->label('Failed at')
                    ->dateTime('M j, Y g:i A T')
                    ->timezone(HealthReport::DisplayTimezone),
                TextColumn::make('exception')
                    ->label('Exception')
                    ->state(fn (FailedJob $record): string => $record->exceptionSummary()),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label('Retry failed job')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->requiresConfirmation()
                    ->modalHeading('Retry this failed job?')
                    ->modalDescription('Retrying can resend emails that this job already tried to send.')
                    ->action(function (FailedJob $record): void {
                        Artisan::call('queue:retry', ['id' => [$record->uuid]]);

                        Notification::make()
                            ->title('Failed job queued for retry')
                            ->success()
                            ->send();
                    }),
            ])
            ->emptyStateHeading('No failed jobs')
            ->paginated([10, 25, 50]);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('retryAll')
                ->label('Retry all')
                ->icon(Heroicon::OutlinedArrowPath)
                ->requiresConfirmation()
                ->modalHeading('Retry all failed jobs?')
                ->modalDescription('Retrying can resend emails that these jobs already tried to send.')
                ->action(function (): void {
                    Artisan::call('queue:retry', ['id' => ['all']]);

                    Notification::make()
                        ->title('Failed jobs queued for retry')
                        ->success()
                        ->send();
                }),
            Action::make('sendTestEmail')
                ->label('Send test email')
                ->icon(Heroicon::OutlinedEnvelope)
                ->action(function (): void {
                    $user = auth()->user();

                    if (! $user instanceof User) {
                        return;
                    }

                    Mail::to($user->email)->queue(new OpsTestMail);

                    Notification::make()
                        ->title('Test email queued')
                        ->body('It will be sent to '.$user->email.' when the queue worker runs.')
                        ->success()
                        ->send();
                }),
        ];
    }
}
