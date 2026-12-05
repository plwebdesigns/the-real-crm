<?php

namespace App\Http\Resources\V1;

use App\Models\LeadActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LeadActivity
 */
class ActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lead_id' => $this->lead_id,
            'type' => $this->type?->value,
            'direction' => $this->direction?->value,
            'body' => $this->body,
            'happened_at' => $this->happened_at,
            'user' => [
                'id' => $this->user?->id,
                'name' => $this->user?->name,
            ],
            'meta' => $this->safeMeta(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * Subject and delivery status only. Message ids and inbound signing material stay off the API.
     *
     * @return array<string, string>
     */
    private function safeMeta(): array
    {
        $meta = is_array($this->meta) ? $this->meta : [];
        $safe = [];

        foreach (['subject', 'status'] as $key) {
            if (isset($meta[$key]) && is_scalar($meta[$key]) && (string) $meta[$key] !== '') {
                $safe[$key] = (string) $meta[$key];
            }
        }

        return $safe;
    }
}
