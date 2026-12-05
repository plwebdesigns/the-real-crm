<?php

namespace App\Http\Resources\V1;

use App\Models\Sale;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Sale
 */
class SaleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lead_id' => $this->lead_id,
            'office' => LocationResource::make($this->whenLoaded('location')),
            'status' => NamedLookupResource::make($this->whenLoaded('status')),
            'type' => $this->sale_type?->value,
            'address' => [
                'street' => $this->street_address,
                'city' => $this->city,
                'state' => $this->state,
                'postal_code' => $this->postal_code,
            ],
            'price' => $this->price,
            'commission_percentage' => $this->commission_percentage,
            'gross_commission' => $this->gross_commission,
            'brokerage_fee' => $this->brokerage_fee,
            'expected_close_at' => $this->expected_close_at,
            'closed_at' => $this->closed_at,
            'agents' => $this->when(
                $this->relationLoaded('agents'),
                fn (): array => $this->agents->map(fn (User $agent): array => [
                    'id' => $agent->id,
                    'name' => $agent->name,
                    'commission_percent' => $agent->pivot?->commission_percent,
                    'net_commission' => $agent->pivot?->net_commission,
                ])->all(),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
