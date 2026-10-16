<?php

namespace App\Http\Requests\Users;

use Illuminate\Validation\Rule;

class UpdateUserStatusRequest extends ManageUserRequest
{
    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        return (int) $this->route('user') !== (int) $this->user()->getKey()
            || $this->input('status') !== 'inactive';
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'organization_id' => ['prohibited'],
        ];
    }
}
