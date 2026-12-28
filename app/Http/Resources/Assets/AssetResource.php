<?php

namespace App\Http\Resources\Assets;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'type' => $this->type,
            'site_id' => $this->site_id,
            'status' => $this->status->value,
            'description' => $this->description,
            'manufacturer' => $this->manufacturer,
            'model' => $this->model,
            'serial_number' => $this->when(
                $request->user()?->role === 'maintenance_manager',
                $this->serial_number,
            ),
            'site' => $this->whenLoaded(
                'site',
                fn ($site) => [
                    'id' => $site->id,
                    'name' => $site->name,
                ],
            ),
            'critical_services' => $this->whenLoaded(
                'criticalServices',
                fn ($services) => $services
                    ->map(fn ($service) => [
                        'id' => $service->id,
                        'name' => $service->name,
                        'criticality' => $service->criticality,
                    ])
                    ->values(),
            ),
            'maintenance_history' => $this->whenLoaded(
                'workOrders',
                fn ($orders) => $orders->map(fn ($order) => [
                    'completed_at' => $order->completed_at?->toISOString(),
                    'maintenance_type' => $order->maintenance_type,
                    'issue_summary' => $order->issue?->description,
                    'repair_notes' => $order->repair_notes,
                ]),
            ),
        ];
    }
}
