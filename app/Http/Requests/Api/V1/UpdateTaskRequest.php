<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\TaskType;
use App\Support\FreeText;
use Illuminate\Validation\Rule;

class UpdateTaskRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sale_id' => ['sometimes', 'nullable', 'integer'],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'type' => ['sometimes', Rule::enum(TaskType::class)],
            'due_at' => ['sometimes', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:'.FreeText::MAX_LENGTH],
        ];
    }
}
