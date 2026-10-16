<?php

namespace App\Http\Requests\Users;

use Illuminate\Validation\Rule;

class StoreUserRequest extends ManageUserRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in(['maintenance_manager', 'technician', 'reporter'])],
            'password' => ['required', 'string'],
            'organization_id' => ['prohibited'],
        ];
    }
}
