<?php

namespace App\Http\Requests\Services;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'criticality' => ['sometimes', 'required', Rule::in(['critical', 'important', 'normal'])],
            'description' => ['sometimes', 'nullable', 'string'],
            'organization_id' => ['prohibited'],
        ];
    }
}
