<?php

namespace App\Http\Requests\WorkOrders;

use Illuminate\Foundation\Http\FormRequest;

class ViewTechnicianWorkOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role, ['maintenance_manager', 'technician'], true);
    }

    public function rules(): array
    {
        return [];
    }
}
