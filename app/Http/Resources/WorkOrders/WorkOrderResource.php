<?php

namespace App\Http\Resources\WorkOrders;

use App\Support\WorkOrderCost;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'issue_id' => $this->issue_id,
            'issue' => $this->whenLoaded('issue', fn (): ?array => $this->issue ? [
                'id' => $this->issue->id,
                'description' => $this->issue->description,
            ] : null),
            'asset' => $this->whenLoaded('issue', fn (): ?array => $this->issue?->asset ? [
                'id' => $this->issue->asset->id,
                'name' => $this->issue->asset->name,
            ] : null),
            'organization_id' => $this->organization_id,
            'created_by' => $this->created_by,
            'assigned_to' => $this->assigned_to,

            'status' => $this->status,
            'maintenance_type' => $this->maintenance_type,
            'external_provider_name' => $this->external_provider_name,
            'external_provider_contact' => $this->external_provider_contact,
            'external_reason' => $this->external_reason,
            'external_service_cost' => $this->external_service_cost,
            'parts' => $this->whenLoaded('parts', fn () => WorkOrderPartResource::collection($this->parts)),
            'total_cost' => $this->whenLoaded('parts', fn () => WorkOrderCost::total($this->resource)),
            'diagnosis' => $this->diagnosis,
            'repair_notes' => $this->repair_notes,

            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),

            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
