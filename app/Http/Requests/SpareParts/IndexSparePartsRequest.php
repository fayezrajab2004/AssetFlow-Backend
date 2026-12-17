<?php

namespace App\Http\Requests\SpareParts;

use Illuminate\Foundation\Http\FormRequest;

class IndexSparePartsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }
}
