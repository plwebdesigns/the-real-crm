<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Sale;

class IndexSalesRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Sale::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->indexRules(['created_at', 'updated_at', 'expected_close_at', 'closed_at']),
            'status' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expected_close_before' => ['sometimes', 'nullable', 'date'],
            'closed' => ['sometimes', 'boolean'],
            'location_id' => ['sometimes', 'nullable', 'integer'],
            'include' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
