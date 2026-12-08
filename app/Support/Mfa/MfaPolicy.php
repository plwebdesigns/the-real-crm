<?php

namespace App\Support\Mfa;

use App\Models\User;
use App\Support\Audit\DemoPrivacy;

final class MfaPolicy
{
    public function enforcementEnabled(): bool
    {
        if (DemoPrivacy::enabled()) {
            return false;
        }

        return (bool) config('security.mfa_enforcement');
    }

    public function isRequiredFor(User $user): bool
    {
        if (! $this->enforcementEnabled()) {
            return false;
        }

        $role = $user->role?->value;
        $requiredRoles = config('security.mfa_required_roles', []);

        if (is_string($role) && in_array($role, $requiredRoles, true)) {
            return true;
        }

        if ($user->location_id === null) {
            return false;
        }

        return (bool) $user->location?->require_mfa_for_all;
    }

    public function hasEnabledProvider(User $user): bool
    {
        return $user->hasEnabledMfa();
    }
}
