<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Task;

class IndexTasksRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Task::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->indexRules(['created_at', 'updated_at', 'due_at']),
            'open' => ['sometimes', 'boolean'],
            'due_before' => ['sometimes', 'nullable', 'date'],
            'assignee_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
