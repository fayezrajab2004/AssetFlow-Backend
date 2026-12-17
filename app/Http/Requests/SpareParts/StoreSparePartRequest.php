<?php

namespace App\Http\Requests\SpareParts;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSparePartRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'code' => [
                'required', 'string', 'max:100',
                Rule::unique('spare_parts')->where('organization_id', $this->user()->organization_id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string'],
            'reference_unit_cost' => ['nullable', 'numeric', 'decimal:0,2', 'between:0,9999999999.99'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'organization_id' => ['prohibited'],
        ];
    }
}
