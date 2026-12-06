<?php

namespace App\Http\Resources\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $canSeeDetails = $viewer instanceof User && $viewer->can('viewAny', User::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->when($canSeeDetails, $this->email),
            'role' => $this->when($canSeeDetails, $this->role?->value),
            'location_id' => $this->when($canSeeDetails, $this->location_id),
        ];
    }
}
