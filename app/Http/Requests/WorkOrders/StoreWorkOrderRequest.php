<?php

namespace App\Http\Requests\WorkOrders;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWorkOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'issue_id' => ['required', 'integer'],
            'maintenance_type' => ['sometimes', Rule::in(['internal', 'external'])],
            'external_provider_name' => [Rule::requiredIf($this->input('maintenance_type') === 'external'), 'string', 'max:255'],
            'external_provider_contact' => ['sometimes', 'nullable', 'string', 'max:255'],
            'external_reason' => [Rule::requiredIf($this->input('maintenance_type') === 'external'), 'string', 'max:10000'],
            'external_service_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
        ];
    }
}
