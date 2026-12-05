<?php

namespace App\Policies\Concerns;

use App\Models\User;

trait AllowsSuperAdministrators
{
    public function viewAny(User $user): bool
    {
        return $user->seesAllOffices();
    }

    public function view(User $user, mixed $model): bool
    {
        return $user->seesAllOffices();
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
