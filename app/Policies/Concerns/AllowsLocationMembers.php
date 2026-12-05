<?php

namespace App\Policies\Concerns;

use App\Models\Lead;
use App\Models\Sale;
use App\Models\User;

trait AllowsLocationMembers
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Lead|Sale $model): bool
    {
        return $user->canAccessLocation($model->location_id);
    }

    public function create(User $user): bool
    {
        return ! $user->isReadOnly();
    }

    public function update(User $user, Lead|Sale $model): bool
    {
        return ! $user->isReadOnly() && $user->canAccessLocation($model->location_id);
    }

    /**
     * Agents may create, view, and update a lead or sale in their office.
     * Only an office manager or a super admin may delete one. A broker is
     * read-only. Assignment-only lead visibility is a later phase.
     */
    public function delete(User $user, Lead|Sale $model): bool
    {
        return $user->canAdminister() && $user->canAccessLocation($model->location_id);
    }

    public function deleteAny(User $user): bool
    {
        return $user->canAdminister();
    }
}
