<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\SaleType;
use App\Models\Lead;
use Illuminate\Validation\Rule;

class IndexLeadsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Lead::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->indexRules(['created_at', 'updated_at', 'last_touched']),
            'status' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status_id' => ['sometimes', 'nullable', 'integer'],
            'source_id' => ['sometimes', 'nullable', 'integer'],
            'type' => ['sometimes', 'nullable', Rule::enum(SaleType::class)],
            'location_id' => ['sometimes', 'nullable', 'integer'],
            'agent_id' => ['sometimes', 'nullable', 'integer'],
            'updated_after' => ['sometimes', 'nullable', 'date'],
            'created_after' => ['sometimes', 'nullable', 'date'],
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'trashed' => ['sometimes', 'boolean'],
            'include' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
