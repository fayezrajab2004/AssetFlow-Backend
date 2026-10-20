<?php

namespace App\Http\Requests\Issues;

use Illuminate\Foundation\Http\FormRequest;

class ViewIssueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array(
            $this->user()?->role,
            ['maintenance_manager', 'reporter'],
            true,
        );
    }

    public function rules(): array
    {
        return [];
    }
}
