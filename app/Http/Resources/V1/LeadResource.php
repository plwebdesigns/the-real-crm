<?php

namespace App\Http\Resources\V1;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Lead
 */
class LeadResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'type' => $this->type?->value,
            'status' => NamedLookupResource::make($this->whenLoaded('status')),
            'source' => NamedLookupResource::make($this->whenLoaded('source')),
            'office' => LocationResource::make($this->whenLoaded('office')),
            'agents' => $this->when(
                $this->relationLoaded('agents'),
                fn (): array => $this->agents->map(fn (User $agent): array => [
                    'id' => $agent->id,
                    'name' => $agent->name,
                ])->all(),
            ),
            'property_location' => $this->location,
            'property_type' => $this->property_type,
            'price_range' => $this->price_range,
            'bedrooms' => $this->bedrooms,
            'bathrooms' => $this->bathrooms,
            'garage' => $this->garage,
            'pool' => $this->pool,
            'notes' => $this->notes,
            'email_opt_out_at' => $this->email_opt_out_at,
            'assigned_at' => $this->assigned_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->when(
                $user instanceof User && $user->canAdminister(),
                $this->deleted_at,
            ),
            'activities' => ActivityResource::collection($this->whenLoaded('activities')),
            'tasks' => TaskResource::collection($this->whenLoaded('tasks')),
            'sale' => $this->when(
                $this->relationLoaded('sale') && $this->sale !== null,
                fn (): SaleResource => SaleResource::make($this->sale),
            ),
        ];
    }
}
