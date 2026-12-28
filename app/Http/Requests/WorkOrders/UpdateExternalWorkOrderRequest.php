<?php

namespace App\Http\Requests\WorkOrders;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExternalWorkOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['in_progress', 'completed'])],
            'external_provider_name' => ['sometimes', 'required', 'string', 'max:255'],
            'external_provider_contact' => ['sometimes', 'nullable', 'string', 'max:255'],
            'external_reason' => ['sometimes', 'required', 'string', 'max:10000'],
            'external_service_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'diagnosis' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'repair_notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }
}
