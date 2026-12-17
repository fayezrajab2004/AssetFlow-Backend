<?php

namespace App\Http\Requests\SiteStocks;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSiteStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'minimum_stock_level' => ['required', 'integer:strict', 'min:0', 'max:4294967295'],
            'quantity' => ['missing'],
            'organization_id' => ['missing'],
            'site_id' => ['missing'],
            'spare_part_id' => ['missing'],
        ];
    }
}
