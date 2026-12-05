<?php

namespace App\Policies;

use App\Models\MilestoneTemplate;
use App\Models\User;

class MilestoneTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAdminister();
    }

    public function view(User $user, MilestoneTemplate $template): bool
    {
        return $this->manages($user, $template);
    }

    public function create(User $user): bool
    {
        return $user->canAdminister();
    }

    public function update(User $user, MilestoneTemplate $template): bool
    {
        return $this->manages($user, $template);
    }

    public function delete(User $user, MilestoneTemplate $template): bool
    {
        return $this->manages($user, $template);
    }

    public function deleteAny(User $user): bool
    {
        return $user->canAdminister();
    }

    /**
     * Office managers edit their own office. Brokers and super admins edit every office.
     */
    private function manages(User $user, MilestoneTemplate $template): bool
    {
        if (! $user->canAdminister()) {
            return false;
        }

        if ($user->seesAllOffices()) {
            return true;
        }

        return $user->isOfficeManager()
            && $template->location_id !== null
            && $user->location_id !== null
            && (int) $user->location_id === (int) $template->location_id;
    }
}
