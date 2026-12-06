<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\DuplicateLeadBehavior;
use App\Enums\SaleType;
use App\Models\Lead;
use App\Support\FreeText;
use Illuminate\Validation\Rule;

class StoreLeadRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Lead::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:50', 'required_without:email'],
            'type' => ['required', Rule::enum(SaleType::class)],
            'lead_status_id' => ['required', 'integer', Rule::exists('lead_statuses', 'id')],
            'lead_source_id' => ['required', 'integer', Rule::exists('lead_sources', 'id')],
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
            'on_duplicate' => ['sometimes', Rule::enum(DuplicateLeadBehavior::class)],
            'include' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required_without' => 'An email or a phone number is required.',
            'phone.required_without' => 'An email or a phone number is required.',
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

    public function onDuplicate(): DuplicateLeadBehavior
    {
        $value = $this->input('on_duplicate', $this->query('on_duplicate', DuplicateLeadBehavior::Reject->value));

        return DuplicateLeadBehavior::parse($value);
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
