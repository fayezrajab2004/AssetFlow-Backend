<?php

namespace App\Http\Requests\Issues;

use Illuminate\Foundation\Http\FormRequest;

class ListMyIssuesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'reporter';
    }

    public function rules(): array
    {
        return [
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string'],
        ];
    }
}
