<?php

namespace App\Policies\Concerns;

use App\Models\User;

/**
 * Firm-wide lookup rows. Office managers may read them.
 * Brokers and super admins may change them. The rows are still firm-wide.
 */
trait AllowsFirmLookupReaders
{
    public function viewAny(User $user): bool
    {
        return $user->canViewFirmLookups();
    }

    public function view(User $user, mixed $model): bool
    {
        return $user->canViewFirmLookups();
    }

    public function create(User $user): bool
    {
        return $user->seesAllOffices();
    }

    public function update(User $user, mixed $model): bool
    {
        return $user->seesAllOffices();
    }

    public function delete(User $user, mixed $model): bool
    {
        return $user->seesAllOffices();
    }

    public function deleteAny(User $user): bool
    {
        return $user->seesAllOffices();
    }
}
