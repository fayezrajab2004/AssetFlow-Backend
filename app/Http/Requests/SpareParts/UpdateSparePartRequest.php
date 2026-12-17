<?php

namespace App\Http\Requests\SpareParts;

use App\Models\SparePart;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSparePartRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->user()?->role !== 'maintenance_manager') {
            return false;
        }

        SparePart::where('organization_id', $this->user()->organization_id)
            ->findOrFail($this->route('sparePart'));

        return true;
    }

    public function rules(): array
    {
        return [
            'code' => [
                'sometimes', 'required', 'string', 'max:100',
                Rule::unique('spare_parts')
                    ->where('organization_id', $this->user()->organization_id)
                    ->ignore($this->route('sparePart')),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'unit' => ['sometimes', 'required', 'string', 'max:50'],
            'description' => ['sometimes', 'nullable', 'string'],
            'reference_unit_cost' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'between:0,9999999999.99'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'organization_id' => ['prohibited'],
        ];
    }
}
