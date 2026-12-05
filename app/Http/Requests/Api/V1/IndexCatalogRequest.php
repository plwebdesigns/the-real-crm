<?php

namespace App\Http\Requests\Api\V1;

class IndexCatalogRequest extends ApiFormRequest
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
            ...$this->indexRules(['name', 'id']),
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'location_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
