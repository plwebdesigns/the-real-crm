<?php

namespace App\Policies\Concerns;

use App\Models\User;

/**
 * Firm-wide lookup rows. Office managers and brokers may read them.
 * Only a super admin may change them, because a slug is shared by every office.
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
        return $user->isSuperAdmin();
    }

    public function update(User $user, mixed $model): bool
    {
        return $user->isSuperAdmin();
    }

    public function delete(User $user, mixed $model): bool
    {
        return $user->isSuperAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSuperAdmin();
    }
}
