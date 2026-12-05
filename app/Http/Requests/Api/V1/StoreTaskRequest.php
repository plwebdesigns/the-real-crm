<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\TaskType;
use App\Models\Task;
use App\Support\FreeText;
use Illuminate\Validation\Rule;

class StoreTaskRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Task::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lead_id' => ['sometimes', 'integer'],
            'sale_id' => ['sometimes', 'nullable', 'integer'],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'type' => ['required', Rule::enum(TaskType::class)],
            'due_at' => ['required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:'.FreeText::MAX_LENGTH],
        ];
    }
}
