<?php

namespace App\Http\Resources\WorkOrders;

use App\Support\WorkOrderCost;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MaintenanceHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'issue_id' => $this->issue_id,
            'status' => $this->status,
            'maintenance_type' => $this->maintenance_type,
            'external_provider_name' => $this->external_provider_name,
            'external_provider_contact' => $this->external_provider_contact,
            'external_reason' => $this->external_reason,
            'external_service_cost' => $this->external_service_cost,
            'parts' => WorkOrderPartResource::collection($this->parts),
            'total_cost' => WorkOrderCost::total($this->resource),
            'diagnosis' => $this->diagnosis,
            'repair_notes' => $this->repair_notes,
            'technician_id' => $this->technician?->id,
            'technician_name' => $this->technician?->name,
            'completed_at' => $this->completed_at?->toISOString(),
        ];
    }
}
