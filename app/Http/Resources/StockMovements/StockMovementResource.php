<?php

namespace App\Http\Resources\StockMovements;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'stock_operation_id' => $this->stock_operation_id,
            'actor_id' => $this->operation->actor_id,
            'type' => $this->operation->type->value,
            'site_id' => $this->site_id,
            'spare_part_id' => $this->spare_part_id,
            'quantity_change' => $this->quantity_change,
            'quantity_before' => $this->quantity_before,
            'quantity_after' => $this->quantity_after,
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
