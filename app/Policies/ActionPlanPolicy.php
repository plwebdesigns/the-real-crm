<?php

namespace App\Policies;

use App\Models\ActionPlan;
use App\Models\User;

class ActionPlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAdminister() || $user->isBroker();
    }

    public function view(User $user, ActionPlan $plan): bool
    {
        return $this->canSee($user, $plan);
    }

    public function create(User $user): bool
    {
        return $user->canAdminister();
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
        return $user->canAdminister();
    }

    /**
     * Brokers and super admins can see every plan, including firm-wide ones.
     * An office manager sees plans for their office only.
     */
    private function canSee(User $user, ActionPlan $plan): bool
    {
        if ($user->seesAllOffices()) {
            return true;
        }

        if (! $user->isOfficeManager()) {
            return false;
        }

        return $plan->location_id !== null
            && $user->location_id !== null
            && $user->location_id === $plan->location_id;
    }

    /**
     * Firm-wide plans have a null office and are limited to super admins.
     * Brokers can see a plan and cannot change it.
     */
    private function manages(User $user, ActionPlan $plan): bool
    {
        if ($user->isReadOnly() || ! $user->canAdminister()) {
            return false;
        }

        if ($user->seesAllOffices()) {
            return true;
        }

        return $plan->location_id !== null
            && $user->location_id !== null
            && $user->location_id === $plan->location_id;
    }
}
