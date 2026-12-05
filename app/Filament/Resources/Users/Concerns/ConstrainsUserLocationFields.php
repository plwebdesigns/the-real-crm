<?php

namespace App\Filament\Resources\Users\Concerns;

use App\Enums\UserRole;
use App\Models\User;

trait ConstrainsUserLocationFields
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function constrainUserLocationFields(array $data): array
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return $data;
        }

        if ($actor->seesAllOffices()) {
            $role = UserRole::parse($data['role'] ?? null);
            $data['role'] = $role->value;

            if (! $role->requiresLocation()) {
                $data['location_id'] = null;
            }

            return $data;
        }

        $data['location_id'] = $actor->location_id;
        $data['role'] = UserRole::Agent->value;

        return $data;
    }
}
