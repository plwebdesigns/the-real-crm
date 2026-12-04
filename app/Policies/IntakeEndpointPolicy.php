<?php

namespace App\Policies;

use App\Models\IntakeEndpoint;
use App\Models\User;
use App\Policies\Concerns\AllowsAdministrators;

class IntakeEndpointPolicy
{
    use AllowsAdministrators;

    public function view(User $user, IntakeEndpoint $endpoint): bool
    {
        return $this->administers($user, $endpoint);
    }

    public function update(User $user, IntakeEndpoint $endpoint): bool
    {
        return $this->administers($user, $endpoint);
    }

    public function delete(User $user, IntakeEndpoint $endpoint): bool
    {
        return $this->administers($user, $endpoint);
    }

    private function administers(User $user, IntakeEndpoint $endpoint): bool
    {
        return $user->is_admin && $user->canAccessLocation($endpoint->location_id);
    }
}
