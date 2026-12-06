<?php

namespace App\Http\Resources\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class MeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $token = $this->currentAccessToken();
        $abilities = is_object($token) && isset($token->abilities) && is_array($token->abilities)
            ? array_values($token->abilities)
            : [];
        $pin = is_object($token) && isset($token->location_id) && $token->location_id !== null
            ? (int) $token->location_id
            : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role?->value,
            'office' => LocationResource::make($this->whenLoaded('location')),
            'abilities' => $abilities,
            'location_id' => $pin,
            'token' => [
                'name' => is_object($token) ? $token->name : null,
                'is_integration' => is_object($token) && (bool) ($token->is_integration ?? false),
                'location_id' => $pin,
            ],
        ];
    }
}
