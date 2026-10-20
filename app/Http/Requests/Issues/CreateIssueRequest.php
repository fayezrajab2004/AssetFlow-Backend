<?php

namespace App\Http\Requests\Issues;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateIssueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'reporter';
    }

    public function rules(): array
    {
        return [
            'asset_id' => [
                'required',
                'integer',
                Rule::exists('assets', 'id')->where(
                    fn (Builder $query) => $query->where(
                        'organization_id',
                        $this->user()?->organization_id,
                    ),
                ),
            ],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'organization_id' => ['prohibited'],
            'reported_by' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
