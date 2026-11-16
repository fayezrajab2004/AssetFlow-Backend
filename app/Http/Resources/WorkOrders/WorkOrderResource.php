<?php

namespace App\Http\Resources\WorkOrders;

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
            'diagnosis' => $this->diagnosis,
            'repair_notes' => $this->repair_notes,

            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),

            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
