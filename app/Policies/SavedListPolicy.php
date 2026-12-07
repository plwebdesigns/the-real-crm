<?php

namespace App\Policies;

use App\Models\Location;
use App\Models\SavedList;
use App\Models\User;

class SavedListPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SavedList $savedList): bool
    {
        if ($savedList->user_id === $user->id) {
            return true;
        }

        if (! $savedList->isOfferedToOthers()) {
            return false;
        }

        return $user->canAccessLocation((int) $savedList->location_id);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, SavedList $savedList): bool
    {
        return $savedList->user_id === $user->id;
    }

    public function delete(User $user, SavedList $savedList): bool
    {
        if ($savedList->user_id === $user->id) {
            return true;
        }

        if ($user->isDeactivated() || ! $savedList->is_shared || $savedList->location_id === null) {
            return false;
        }

        if ($user->isBroker() || $user->isSuperAdmin()) {
            return true;
        }

        return $user->isOfficeManager()
            && $user->location_id !== null
            && (int) $user->location_id === (int) $savedList->location_id;
    }

    /**
     * Agents keep personal lists. Office managers share with their office.
     * Brokers and super admins share with an office they choose.
     *
     * Call `can('share', SavedList::class)` for the ability, or
     * `can('share', [SavedList::class, $office])` for one office.
     */
    public function share(User $user, mixed $office = null): bool
    {
        if (is_string($office)) {
            $office = null;
        }

        if ($user->isAgent()) {
            return false;
        }

        if ($user->isOfficeManager()) {
            if ($user->location_id === null) {
                return false;
            }

            return ! $office instanceof Location
                || (int) $user->location_id === (int) $office->id;
        }

        if ($user->isBroker() || $user->isSuperAdmin()) {
            return ! $office instanceof Location
                || Location::query()->whereKey($office->id)->exists();
        }

        return false;
    }
}
