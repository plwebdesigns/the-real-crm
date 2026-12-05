<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\Sale;
use App\Models\User;
use App\Policies\Concerns\AllowsLocationMembers;

class LeadPolicy
{
    use AllowsLocationMembers;

    public function view(User $user, Lead|Sale $model): bool
    {
        return $model instanceof Lead && $this->canSeeLead($user, $model);
    }

    public function update(User $user, Lead|Sale $model): bool
    {
        return $model instanceof Lead
            && ! $user->isReadOnly()
            && $this->canSeeLead($user, $model);
    }

    /**
     * Office members see the shared pipeline unless the office limits agents
     * to assigned leads. Brokers and super admins see every office. Create
     * stays open for an agent, and delete stays with someone who can administer.
     */
    private function canSeeLead(User $user, Lead $lead): bool
    {
        if (! $user->canAccessLocation($lead->location_id)) {
            return false;
        }

        if (! $user->seesOnlyAssignedLeads()) {
            return true;
        }

        return $lead->agents()->whereKey($user->id)->exists();
    }
}
