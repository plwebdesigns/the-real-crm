<?php

namespace App\Support\Api;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The signed-in API user plus the token's optional office pin.
 *
 * The pin is applied after visibleTo() and only removes offices.
 */
final class ApiContext
{
    public function __construct(
        public User $user,
        public ?int $pinnedLocationId,
    ) {}

    public static function from(Request $request): self
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401, 'Unauthenticated.');
        }

        $token = $user->currentAccessToken();
        $pin = $token instanceof PersonalAccessToken ? $token->pinnedLocationId() : null;

        return new self($user, $pin);
    }
}
