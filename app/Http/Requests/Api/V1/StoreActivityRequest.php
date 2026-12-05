<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\LeadActivityDirection;
use App\Enums\LeadActivityType;
use App\Models\LeadActivity;
use App\Support\FreeText;
use Illuminate\Validation\Rule;

class StoreActivityRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', LeadActivity::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(LeadActivityType::class)],
            'body' => ['required', 'string', 'max:'.FreeText::MAX_LENGTH],
            'happened_at' => ['sometimes', 'nullable', 'date'],
            'direction' => ['sometimes', 'nullable', Rule::enum(LeadActivityDirection::class)],
            'meta' => ['sometimes', 'array'],
            'meta.subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'meta.status' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
