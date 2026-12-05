<?php

namespace App\Policies;

use App\Models\LeadActivity;
use App\Models\User;

class LeadActivityPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, LeadActivity $leadActivity): bool
    {
        return $this->canAccessLead($user, $leadActivity);
    }

    public function create(User $user): bool
    {
        return ! $user->isReadOnly();
    }

    public function update(User $user, LeadActivity $leadActivity): bool
    {
        return ! $user->isReadOnly() && $this->canAccessLead($user, $leadActivity);
    }

    public function delete(User $user, LeadActivity $leadActivity): bool
    {
        return ! $user->isReadOnly() && $this->canAccessLead($user, $leadActivity);
    }

    /**
     * Office members still see every activity on a lead in their office.
     * Assignment-only activity visibility waits for the per-office setting.
     */
    private function canAccessLead(User $user, LeadActivity $leadActivity): bool
    {
        return $user->canAccessLocation($leadActivity->lead?->location_id);
    }
}
