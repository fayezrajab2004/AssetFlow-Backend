<?php

namespace App\Http\Resources\Issues;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class IssueResource extends JsonResource
{
    /** @var array{level: string, affected_services: list<array{id: int, name: string, criticality: string}>}|null */
    private ?array $impact = null;

    /**
     * @param  array{level: string, affected_services: list<array{id: int, name: string, criticality: string}>}  $impact
     */
    public function withImpact(array $impact): static
    {
        $this->impact = $impact;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'asset_id' => $this->asset_id,
            'reported_by' => $this->reported_by,
            'description' => $this->description,
            'status' => $this->status->value,
            'asset' => $this->whenLoaded(
                'asset',
                fn () => [
                    'id' => $this->asset->id,
                    'name' => $this->asset->name,
                    'code' => $this->asset->code,
                ],
            ),
            'reporter' => $this->whenLoaded(
                'reporter',
                fn () => [
                    'id' => $this->reporter->id,
                    'name' => $this->reporter->name,
                ],
            ),
            'impact' => $this->when($this->impact !== null, fn () => $this->impact),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
