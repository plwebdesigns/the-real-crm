<?php

namespace App\Http\Resources\V1;

use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Task
 */
class TaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lead_id' => $this->lead_id,
            'sale_id' => $this->sale_id,
            'type' => $this->type?->value,
            'due_at' => $this->due_at,
            'notes' => $this->notes,
            'completed_at' => $this->completed_at,
            'needs_admin_assignment' => $this->needs_admin_assignment,
            'assignee' => $this->when(
                $this->relationLoaded('user') && $this->user !== null,
                fn (): array => [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                ],
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
