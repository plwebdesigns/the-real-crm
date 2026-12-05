<?php

namespace App\Policies;

use App\Models\Lead;
use App\Models\Task;
use App\Models\User;

class TaskPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Task $task): bool
    {
        return $this->canViewLead($user, $task);
    }

    public function create(User $user): bool
    {
        return ! $user->isReadOnly();
    }

    public function update(User $user, Task $task): bool
    {
        return $this->canUpdateLead($user, $task);
    }

    public function delete(User $user, Task $task): bool
    {
        return $this->canUpdateLead($user, $task);
    }

    /**
     * The bulk action is offered to anyone who can edit leads. Each selected
     * task is still checked with delete(), which follows that task's lead,
     * so an agent only removes tasks on leads they can update.
     */
    public function deleteAny(User $user): bool
    {
        return ! $user->isReadOnly();
    }

    private function canViewLead(User $user, Task $task): bool
    {
        $lead = $task->lead;

        return $lead instanceof Lead && $user->can('view', $lead);
    }

    private function canUpdateLead(User $user, Task $task): bool
    {
        $lead = $task->lead;

        return $lead instanceof Lead && $user->can('update', $lead);
    }
}
