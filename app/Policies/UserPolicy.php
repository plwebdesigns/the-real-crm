<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAdminister() || $user->isBroker();
    }

    public function view(User $user, User $model): bool
    {
        if ($user->isBroker()) {
            return true;
        }

        return $this->administers($user, $model);
    }

    public function create(User $user): bool
    {
        return $user->canAdminister();
    }

    public function update(User $user, User $model): bool
    {
        return $this->administers($user, $model);
    }

    /**
     * Hard delete stays available to a super admin and is kept off the
     * Agents table. Deactivate is the normal way to remove access.
     */
    public function delete(User $user, User $model): bool
    {
        if (! $user->seesAllOffices()) {
            return false;
        }

        return ! $this->wouldRemoveLastActiveSuperAdmin($model);
    }

    public function deleteAny(User $user): bool
    {
        return $user->seesAllOffices();
    }

    public function deactivate(User $user, User $model): bool
    {
        if ($model->isDeactivated()) {
            return false;
        }

        return $this->mayChangeActiveState($user, $model);
    }

    public function reactivate(User $user, User $model): bool
    {
        if (! $model->isDeactivated()) {
            return false;
        }

        return $this->mayChangeActiveState($user, $model);
    }

    /**
     * Office managers reset agents in their office. Brokers and super admins
     * reset anyone except themselves. A person turns their own MFA off
     * from the profile, which asks for a code.
     */
    public function resetMfa(User $user, User $model): bool
    {
        if ($user->is($model)) {
            return false;
        }

        return $this->administers($user, $model);
    }

    /**
     * A super admin manages every role. An office manager manages agents in
     * their office, and cannot edit a broker, a super admin, or another
     * office manager.
     */
    private function administers(User $user, User $model): bool
    {
        if ($user->seesAllOffices()) {
            return true;
        }

        if (! $user->isOfficeManager() || ! $model->isAgent()) {
            return false;
        }

        return $user->canAccessLocation($model->location_id);
    }

    private function mayChangeActiveState(User $user, User $model): bool
    {
        if ($user->seesAllOffices()) {
            return ! $this->wouldRemoveLastActiveSuperAdmin($model);
        }

        if (! $user->isOfficeManager() || $user->is($model)) {
            return false;
        }

        return $model->isAgent() && $user->canAccessLocation($model->location_id);
    }

    private function wouldRemoveLastActiveSuperAdmin(User $model): bool
    {
        if (! $model->isSuperAdmin() || $model->isDeactivated()) {
            return false;
        }

        return User::query()
            ->where('role', $model->role)
            ->whereNull('deactivated_at')
            ->count() <= 1;
    }
}
