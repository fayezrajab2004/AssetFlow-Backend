<?php

namespace App\Http\Requests\Services;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'criticality' => ['required', Rule::in(['critical', 'important', 'normal'])],
            'description' => ['nullable', 'string'],
            'organization_id' => ['prohibited'],
        ];
    }
}
