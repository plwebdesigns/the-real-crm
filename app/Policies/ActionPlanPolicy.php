<?php

namespace App\Policies;

use App\Models\ActionPlan;
use App\Models\User;

class ActionPlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_admin;
    }

    public function view(User $user, ActionPlan $plan): bool
    {
        return $this->manages($user, $plan);
    }

    public function create(User $user): bool
    {
        return $user->is_admin;
    }

    public function update(User $user, ActionPlan $plan): bool
    {
        return $this->manages($user, $plan);
    }

    public function delete(User $user, ActionPlan $plan): bool
    {
        return $this->manages($user, $plan);
    }

    public function deleteAny(User $user): bool
    {
        return $user->is_admin;
    }

    /**
     * Firm-wide plans have a null office and are limited to super admins.
     */
    private function manages(User $user, ActionPlan $plan): bool
    {
        if (! $user->is_admin) {
            return false;
        }

        if ($user->is_super_admin) {
            return true;
        }

        return $plan->location_id !== null
            && $user->location_id !== null
            && $user->location_id === $plan->location_id;
    }
}
