<?php

namespace App\Http\Requests\WorkOrders;

use Illuminate\Foundation\Http\FormRequest;

class UpdateWorkOrderNotesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'technician';
    }

    public function rules(): array
    {
        return [
            'diagnosis' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'repair_notes' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ];
    }
}
