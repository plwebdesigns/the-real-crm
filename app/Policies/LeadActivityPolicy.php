<?php

namespace App\Policies;

use App\Models\Lead;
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
        return $this->canViewLead($user, $leadActivity);
    }

    public function create(User $user): bool
    {
        return ! $user->isReadOnly();
    }

    public function update(User $user, LeadActivity $leadActivity): bool
    {
        return $this->canUpdateLead($user, $leadActivity);
    }

    public function delete(User $user, LeadActivity $leadActivity): bool
    {
        return $this->canUpdateLead($user, $leadActivity);
    }

    private function canViewLead(User $user, LeadActivity $leadActivity): bool
    {
        $lead = $this->leadIncludingTrashed($leadActivity);

        return $lead instanceof Lead && $user->can('view', $lead);
    }

    private function canUpdateLead(User $user, LeadActivity $leadActivity): bool
    {
        $lead = $this->leadIncludingTrashed($leadActivity);

        if (! $lead instanceof Lead || $lead->trashed()) {
            return false;
        }

        return $user->can('update', $lead);
    }

    private function leadIncludingTrashed(LeadActivity $leadActivity): ?Lead
    {
        $lead = $leadActivity->lead()->withTrashed()->first();

        return $lead instanceof Lead ? $lead : null;
    }
}
