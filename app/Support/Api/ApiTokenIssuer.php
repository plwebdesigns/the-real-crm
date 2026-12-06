<?php

namespace App\Support\Api;

use App\Enums\ApiAbility;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;

final class ApiTokenIssuer
{
    /**
     * @param  list<string>  $abilities
     */
    public function issue(
        User $user,
        string $name,
        array $abilities,
        ?int $locationId,
        bool $integration,
    ): NewAccessToken {
        if ($integration && ! $user->canAdminister()) {
            throw ValidationException::withMessages([
                'name' => 'You cannot create an integration token.',
            ]);
        }

        if ($integration && $user->isOfficeManager()) {
            $locationId = $user->location_id === null ? null : (int) $user->location_id;
        }

        $this->assertPinIsAllowed($user, $locationId, $integration);
        $abilities = $this->normalizeAbilities($abilities);

        $issued = $user->createToken($name, $abilities);
        $issued->accessToken->forceFill([
            'location_id' => $locationId,
            'is_integration' => $integration,
        ])->save();

        return $issued;
    }

    /**
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public function normalizeAbilities(array $abilities): array
    {
        $abilities = array_values(array_unique($abilities));

        if ($abilities === []) {
            throw ValidationException::withMessages([
                'abilities' => 'Choose at least one ability, or full access.',
            ]);
        }

        if (in_array('*', $abilities, true)) {
            return ['*'];
        }

        $unknown = array_diff($abilities, ApiAbility::values());

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'abilities' => 'One or more abilities are not supported.',
            ]);
        }

        return $abilities;
    }

    private function assertPinIsAllowed(User $user, ?int $locationId, bool $integration): void
    {
        if ($integration && $user->isOfficeManager() && $locationId === null) {
            throw ValidationException::withMessages([
                'location_id' => 'An office manager token must stay in their office.',
            ]);
        }

        if ($locationId === null) {
            return;
        }

        if (! Location::query()->whereKey($locationId)->exists()) {
            throw ValidationException::withMessages([
                'location_id' => 'The selected office is invalid.',
            ]);
        }

        if (! $user->canAccessLocation($locationId)) {
            throw ValidationException::withMessages([
                'location_id' => 'You cannot pin a token to that office.',
            ]);
        }
    }

    public function revoke(User $actor, PersonalAccessToken $token): void
    {
        $owner = $token->tokenable;

        if (! $owner instanceof User) {
            abort(404);
        }

        if ($actor->is($owner) || $actor->can('update', $owner)) {
            $token->delete();

            return;
        }

        abort(403);
    }
}
