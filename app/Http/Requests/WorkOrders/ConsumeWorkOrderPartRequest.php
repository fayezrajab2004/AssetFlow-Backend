<?php

namespace App\Http\Requests\WorkOrders;

use App\Models\SiteStock;
use App\Models\StockOperation;
use Illuminate\Foundation\Http\FormRequest;

class ConsumeWorkOrderPartRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'technician';
    }

    public function rules(): array
    {
        return [
            'spare_part_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'between:1,'.SiteStock::MAX_QUANTITY],
            'idempotency_key' => ['required', 'string', 'max:'.StockOperation::IDEMPOTENCY_KEY_MAX_LENGTH],
            'organization_id' => ['prohibited'],
            'site_id' => ['prohibited'],
        ];
    }
}
