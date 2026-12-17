<?php

namespace App\Http\Resources\StockTransfers;

use App\Http\Resources\StockMovements\StockMovementResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockTransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'actor_id' => $this->actor_id,
            'type' => $this->type->value,
            'movements' => StockMovementResource::collection($this->whenLoaded('movements')),
            'created_at' => $this->created_at->toISOString(),
        ];
    }
}
