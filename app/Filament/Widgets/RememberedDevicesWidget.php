<?php

namespace App\Filament\Widgets;

use App\Models\MfaRememberedDevice;
use App\Models\User;
use App\Support\Mfa\RememberedDevices;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class RememberedDevicesWidget extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Remembered devices')
            ->description('Browsers that can skip the authentication code until they expire.')
            ->query($this->deviceQuery())
            ->columns([
                TextColumn::make('user_agent')
                    ->label('Browser')
                    ->formatStateUsing(fn (?string $state): string => self::browserLabel($state))
                    ->placeholder('Unknown browser'),
                TextColumn::make('expires_at')->label('Expires')->dateTime(),
            ])
            ->recordActions([
                Action::make('forget')
                    ->label('Remove')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (MfaRememberedDevice $record): void {
                        $user = auth()->user();

                        if ($user instanceof User) {
                            app(RememberedDevices::class)->forget($user, $record);
                        }
                    }),
            ])
            ->stackedOnMobile()
            ->paginated(false)
            ->emptyStateHeading('No remembered devices');
    }

    /**
     * @return Builder<MfaRememberedDevice>
     */
    private function deviceQuery(): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return MfaRememberedDevice::query()->whereRaw('0 = 1');
        }

        return $user->rememberedDevices()->getQuery()->latest('id');
    }

    private static function browserLabel(?string $agent): string
    {
        if (! is_string($agent) || trim($agent) === '') {
            return 'Unknown browser';
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };

        $system = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') || str_contains($agent, 'Macintosh') => 'macOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'Unknown OS',
        };

        return "{$browser} on {$system}";
    }
}
