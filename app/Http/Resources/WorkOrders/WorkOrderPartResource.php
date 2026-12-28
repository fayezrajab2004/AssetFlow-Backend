<?php

namespace App\Http\Resources\WorkOrders;

use App\Support\WorkOrderCost;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkOrderPartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'spare_part_id' => $this->spare_part_id,
            'spare_part_name' => $this->whenLoaded('sparePart', fn () => $this->sparePart?->name),
            'site_id' => $this->site_id,
            'stock_movement_id' => $this->stock_movement_id,
            'stock_operation_id' => $this->whenLoaded('stockMovement', fn () => $this->stockMovement?->stock_operation_id),
            'quantity' => $this->quantity,
            'unit_cost_snapshot' => $this->unit_cost_snapshot,
            'line_cost' => WorkOrderCost::line($this->unit_cost_snapshot, $this->quantity),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
