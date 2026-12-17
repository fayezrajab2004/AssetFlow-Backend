<?php

namespace App\Http\Requests\StockMovements;

use App\Enums\StockOperationType;
use App\Models\SiteStock;
use App\Models\StockOperation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'maintenance_manager';
    }

    public function rules(): array
    {
        return [
            'spare_part_id' => ['required', 'integer:strict', 'min:1'],
            'type' => ['required', Rule::enum(StockOperationType::class)->only([
                StockOperationType::StockIn,
                StockOperationType::StockOut,
            ])],
            'quantity' => ['required', 'integer:strict', 'min:1', 'max:'.SiteStock::MAX_QUANTITY],
            'idempotency_key' => ['required', 'string', 'max:'.StockOperation::IDEMPOTENCY_KEY_MAX_LENGTH],
        ];
    }
}
