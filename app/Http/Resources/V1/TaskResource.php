<?php

namespace App\Http\Resources\V1;

use App\Models\Sale;
use App\Models\Task;
use App\Models\User;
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
            'sale_id' => $this->saleIdFor($request),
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

    /**
     * A task can point at a sale the caller is not allowed to open. The id
     * stays null in that case so include=tasks does not reveal it.
     */
    private function saleIdFor(Request $request): ?int
    {
        if ($this->sale_id === null) {
            return null;
        }

        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $sale = $this->relationLoaded('sale') ? $this->sale : Sale::query()->find($this->sale_id);

        if (! $sale instanceof Sale || ! $user->can('view', $sale)) {
            return null;
        }

        return (int) $this->sale_id;
    }
}
