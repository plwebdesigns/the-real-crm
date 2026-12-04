<?php

namespace App\Http\Requests;

use App\Enums\SaleType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreIntakeLeadRequest extends FormRequest
{
    /**
     * The intake middleware already accepted the bearer token or signature.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $blankToNull = ['email', 'phone', 'message', 'external_id', 'type', 'location', 'property_type', 'price_range'];
        $merged = [];

        foreach ($blankToNull as $field) {
            if ($this->input($field) === '') {
                $merged[$field] = null;
            }
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:50', 'required_without:email'],
            'message' => ['nullable', 'string', 'max:5000'],
            'external_id' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', Rule::enum(SaleType::class)],
            'location' => ['nullable', 'string', 'max:255'],
            'property_type' => ['nullable', 'string', 'max:255'],
            'price_range' => ['nullable', 'string', 'max:255'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:99'],
            'bathrooms' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'garage' => ['nullable', 'boolean'],
            'pool' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'first_name.required' => 'The first name field is required.',
            'last_name.required' => 'The last name field is required.',
            'email.required_without' => 'An email or a phone number is required.',
            'phone.required_without' => 'An email or a phone number is required.',
            'email.email' => 'The email field must be a valid email address.',
            'type.enum' => 'The selected type is invalid.',
            'bedrooms.integer' => 'The bedrooms field must be an integer.',
        ];
    }
}
