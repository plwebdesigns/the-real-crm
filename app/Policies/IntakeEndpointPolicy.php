<?php

namespace App\Policies;

use App\Models\IntakeEndpoint;
use App\Models\User;

class IntakeEndpointPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAdminister() || $user->isBroker();
    }

    public function view(User $user, IntakeEndpoint $endpoint): bool
    {
        return ($user->canAdminister() || $user->isBroker())
            && $user->canAccessLocation($endpoint->location_id);
    }

    public function create(User $user): bool
    {
        return $user->canAdminister();
    }

    public function update(User $user, IntakeEndpoint $endpoint): bool
    {
        return $this->administers($user, $endpoint);
    }

    public function delete(User $user, IntakeEndpoint $endpoint): bool
    {
        return $this->administers($user, $endpoint);
    }

    public function deleteAny(User $user): bool
    {
        return $user->canAdminister();
    }

    private function administers(User $user, IntakeEndpoint $endpoint): bool
    {
        return $user->canAdminister() && $user->canAccessLocation($endpoint->location_id);
    }
}
