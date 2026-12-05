<?php

namespace App\Policies;

use App\Models\EmailTemplate;
use App\Models\User;

class EmailTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAdminister();
    }

    public function view(User $user, EmailTemplate $emailTemplate): bool
    {
        return $this->administers($user, $emailTemplate);
    }

    public function create(User $user): bool
    {
        return $user->canAdminister();
    }

    public function update(User $user, EmailTemplate $emailTemplate): bool
    {
        return $this->administers($user, $emailTemplate);
    }

    public function delete(User $user, EmailTemplate $emailTemplate): bool
    {
        return $this->administers($user, $emailTemplate);
    }

    public function deleteAny(User $user): bool
    {
        return $user->canAdminister();
    }

    private function administers(User $user, EmailTemplate $emailTemplate): bool
    {
        return $user->canAdminister() && $user->canAccessLocation($emailTemplate->location_id);
    }
}
