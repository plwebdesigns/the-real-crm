<?php

namespace App\Policies;

use App\Enums\LeadImportStatus;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\User;

class LeadImportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('import', Lead::class);
    }

    public function view(User $user, LeadImport $import): bool
    {
        return $user->can('import', [Lead::class, $import->office]);
    }

    public function undo(User $user, LeadImport $import): bool
    {
        return $import->status === LeadImportStatus::Completed
            && $this->view($user, $import);
    }
}
