<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\Showing;
use App\Models\User;

/**
 * A showing follows the lead. View and update use the lead policy.
 */
class ShowingPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Showing $showing): bool
    {
        $lead = $this->lead($showing);

        return $lead instanceof Lead && $user->can('view', $lead);
    }

    public function create(User $user): bool
    {
        return ! $user->isReadOnly();
    }

    public function update(User $user, Showing $showing): bool
    {
        $lead = $this->lead($showing);

        return $lead instanceof Lead && $user->can('update', $lead);
    }

    public function delete(User $user, Showing $showing): bool
    {
        return $this->update($user, $showing);
    }

    private function lead(Showing $showing): ?Lead
    {
        $lead = $showing->relationLoaded('lead') ? $showing->lead : $showing->lead()->first();

        return $lead instanceof Lead ? $lead : null;
    }
}
