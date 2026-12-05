<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\AllowsSuperAdministrators;

class LocationPolicy
{
    use AllowsSuperAdministrators;

    public function viewAny(User $user): bool
    {
        return $user->seesAllOffices();
    }

    public function view(User $user, mixed $model): bool
    {
        return $user->seesAllOffices();
    }
}
