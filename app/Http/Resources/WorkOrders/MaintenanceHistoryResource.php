<?php

namespace App\Http\Resources\WorkOrders;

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
            'diagnosis' => $this->diagnosis,
            'repair_notes' => $this->repair_notes,
            'technician_id' => $this->technician?->id,
            'technician_name' => $this->technician?->name,
            'completed_at' => $this->completed_at?->toISOString(),
        ];
    }
}
