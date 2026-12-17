<?php

namespace App\Http\Resources\SiteStocks;

use App\Http\Resources\SpareParts\SparePartResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteStockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'site_id' => $this->site_id,
            'spare_part_id' => $this->spare_part_id,
            'quantity' => $this->quantity,
            'minimum_stock_level' => $this->minimum_stock_level,
            'stock_status' => $this->stockStatus(),
            'spare_part' => new SparePartResource($this->whenLoaded('sparePart')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
