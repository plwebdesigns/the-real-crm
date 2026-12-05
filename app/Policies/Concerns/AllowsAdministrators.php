<?php

namespace App\Policies\Concerns;

use App\Models\User;

trait AllowsAdministrators
{
    public function viewAny(User $user): bool
    {
        return $user->canAdminister();
    }

    public function view(User $user, mixed $model): bool
    {
        return $user->canAdminister();
    }

    public function create(User $user): bool
    {
        return $user->canAdminister();
    }

    public function update(User $user, mixed $model): bool
    {
        return $user->canAdminister();
    }

    public function delete(User $user, mixed $model): bool
    {
        return $user->canAdminister();
    }

    public function deleteAny(User $user): bool
    {
        return $user->canAdminister();
    }
}
