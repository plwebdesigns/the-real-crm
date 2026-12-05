<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\LeadActivityDirection;
use App\Enums\LeadActivityType;
use App\Support\FreeText;
use Illuminate\Validation\Rule;

class UpdateActivityRequest extends ApiFormRequest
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
            'type' => ['sometimes', Rule::enum(LeadActivityType::class)],
            'body' => ['sometimes', 'string', 'max:'.FreeText::MAX_LENGTH],
            'happened_at' => ['sometimes', 'date'],
            'direction' => ['sometimes', 'nullable', Rule::enum(LeadActivityDirection::class)],
            'meta' => ['sometimes', 'array'],
            'meta.subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'meta.status' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
