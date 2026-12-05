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

        if ($lead->trashed() && $user->isAgent()) {
            return false;
        }

        if (! $user->seesOnlyAssignedLeads()) {
            return true;
        }

        return $lead->agents()->whereKey($user->id)->exists();
    }

    public function restore(User $user, Lead $lead): bool
    {
        return $lead->trashed()
            && $user->canAdminister()
            && $user->canAccessLocation($lead->location_id);
    }

    public function restoreAny(User $user): bool
    {
        return $user->canAdminister();
    }

    /**
     * Permanent delete is limited to brokers and super admins, and a lead
     * that still has a sale cannot be removed.
     */
    public function forceDelete(User $user, Lead $lead): bool
    {
        if (! $user->seesAllOffices()) {
            return false;
        }

        return ! $lead->sale()->withoutGlobalScope('lead_not_trashed')->exists();
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->seesAllOffices();
    }

    /**
     * Same visibility as update, including the office's own-leads switch.
     * A trashed lead stays closed to email. Brokers are not read-only, so
     * they can send anywhere they can see the lead.
     */
    public function sendEmail(User $user, Lead $lead): bool
    {
        return ! $lead->trashed()
            && ! $user->isReadOnly()
            && $this->canSeeLead($user, $lead);
    }
}
