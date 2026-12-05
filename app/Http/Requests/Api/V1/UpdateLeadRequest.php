<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\SaleType;
use App\Support\FreeText;
use Illuminate\Validation\Rule;

class UpdateLeadRequest extends ApiFormRequest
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
            'first_name' => ['sometimes', 'string', 'max:255'],
            'last_name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'type' => ['sometimes', Rule::enum(SaleType::class)],
            'lead_status_id' => ['sometimes', 'integer', Rule::exists('lead_statuses', 'id')],
            'lead_source_id' => ['sometimes', 'integer', Rule::exists('lead_sources', 'id')],
            'location_id' => ['sometimes', 'nullable', 'integer'],
            'agents' => ['sometimes', 'array'],
            'agents.*' => ['integer', 'distinct'],
            'property_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'property_type' => ['sometimes', 'nullable', 'string', 'max:255'],
            'price_range' => ['sometimes', 'nullable', 'string', 'max:255'],
            'bedrooms' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:99'],
            'bathrooms' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99'],
            'garage' => ['sometimes', 'nullable', 'boolean'],
            'pool' => ['sometimes', 'nullable', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:'.FreeText::MAX_LENGTH],
            'include' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function leadAttributes(): array
    {
        $attributes = $this->safe()->only([
            'first_name',
            'last_name',
            'email',
            'phone',
            'type',
            'lead_status_id',
            'lead_source_id',
            'location_id',
            'property_type',
            'price_range',
            'bedrooms',
            'bathrooms',
            'garage',
            'pool',
            'notes',
        ]);

        if ($this->exists('property_location')) {
            $attributes['location'] = $this->validated('property_location');
        }

        return $attributes;
    }

    /**
     * @return list<int>|null
     */
    public function agentIds(): ?array
    {
        if (! $this->exists('agents')) {
            return null;
        }

        return array_map(intval(...), $this->validated('agents'));
    }
}
