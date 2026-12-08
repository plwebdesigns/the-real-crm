<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Concerns\ConstrainsUserLocationFields;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    use ConstrainsUserLocationFields;

    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            UsersTable::resetMfaAction(),
            UsersTable::unlockMfaAction(),
            UsersTable::deactivateAction(),
            UsersTable::reactivateAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->constrainUserLocationFields($data);
    }

    protected function afterSave(): void
    {
        $user = $this->getRecord();

        if (! $user instanceof User || ! $user->wasChanged('email')) {
            return;
        }

        $user->forceFill([
            'email_verified_at' => null,
        ])->save();

        $user->sendEmailVerificationNotification();
    }
}
