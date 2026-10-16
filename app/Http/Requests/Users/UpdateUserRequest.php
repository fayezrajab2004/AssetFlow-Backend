<?php

namespace App\Http\Requests\Users;

use Illuminate\Validation\Rule;

class UpdateUserRequest extends ManageUserRequest
{
    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        return (int) $this->route('user') !== (int) $this->user()->getKey()
            || ! $this->has('role')
            || $this->input('role') === $this->user()->role;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($this->route('user')),
            ],
            'role' => ['sometimes', 'required', Rule::in(['maintenance_manager', 'technician', 'reporter'])],
            'password' => ['sometimes', 'required', 'string'],
            'organization_id' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
