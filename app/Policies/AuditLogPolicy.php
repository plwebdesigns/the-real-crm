<?php

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;

class AuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAdminister();
    }

    public function view(User $user, AuditLog $auditLog): bool
    {
        if (! $user->canAdminister()) {
            return false;
        }

        if ($user->seesAllOffices()) {
            return true;
        }

        return $user->location_id !== null
            && $auditLog->location_id !== null
            && $user->location_id === $auditLog->location_id;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AuditLog $auditLog): bool
    {
        return false;
    }

    public function delete(User $user, AuditLog $auditLog): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
