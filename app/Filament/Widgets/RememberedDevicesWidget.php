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
                TextColumn::make('user_agent')->label('Browser')->limit(80)->placeholder('Unknown'),
                TextColumn::make('ip_address')->label('IP')->placeholder('—'),
                TextColumn::make('last_used_at')->label('Last used')->dateTime()->placeholder('Never'),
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
}
