<?php

namespace App\Http\Requests\StockTransfers;

use App\Models\SiteStock;
use App\Models\StockOperation;
use Illuminate\Foundation\Http\FormRequest;

class StoreStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'from_site_id' => ['required', 'integer:strict', 'min:1'],
            'to_site_id' => ['required', 'integer:strict', 'min:1', 'different:from_site_id'],
            'spare_part_id' => ['required', 'integer:strict', 'min:1'],
            'quantity' => ['required', 'integer:strict', 'min:1', 'max:'.SiteStock::MAX_QUANTITY],
            'idempotency_key' => ['required', 'string', 'max:'.StockOperation::IDEMPOTENCY_KEY_MAX_LENGTH],
        ];
    }
}
