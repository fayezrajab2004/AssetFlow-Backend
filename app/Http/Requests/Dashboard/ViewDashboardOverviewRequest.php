<?php

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;

class ViewDashboardOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [];
    }
}
