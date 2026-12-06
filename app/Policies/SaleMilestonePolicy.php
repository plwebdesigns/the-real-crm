<?php

namespace App\Policies;

use App\Models\Sale;
use App\Models\SaleMilestone;
use App\Models\User;

/**
 * Milestone edits follow the sale. There is no separate verb on SalePolicy.
 */
class SaleMilestonePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SaleMilestone $milestone): bool
    {
        $sale = $milestone->sale;

        return $sale instanceof Sale && $user->can('view', $sale);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SaleMilestone $milestone): bool
    {
        $sale = $milestone->sale;

        return $sale instanceof Sale && $user->can('update', $sale);
    }

    public function delete(User $user, SaleMilestone $milestone): bool
    {
        return false;
    }
}
