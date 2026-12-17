<?php

namespace App\Http\Controllers\Api;

use App\Enums\StockOperationType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StockMovements\StoreStockMovementRequest;
use App\Http\Resources\StockMovements\StockMovementResource;
use App\Models\Site;
use App\Services\InventoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StockMovementController extends Controller
{
    public function index(Request $request, int $site): AnonymousResourceCollection
    {
        abort_unless($request->user()->role === 'maintenance_manager', 403);

        $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string'],
        ]);

        $organizationId = $request->user()->organization_id;
        $siteRecord = Site::where('organization_id', $organizationId)->findOrFail($site);
        $movements = $siteRecord->stockMovements()
            ->where('organization_id', $organizationId)
            ->withWhereHas('operation', fn ($query) => $query->where('organization_id', $organizationId))
            ->whereHas('sparePart', fn (Builder $query) => $query->where('organization_id', $organizationId))
            ->orderByDesc('id')
            ->cursorPaginate($request->integer('per_page', 20))
            ->withQueryString();

        return StockMovementResource::collection($movements);
    }

    public function store(StoreStockMovementRequest $request, InventoryService $inventory, int $site): JsonResponse
    {
        $movement = $inventory->recordMovement(
            $request->user(),
            $site,
            $request->validated('spare_part_id'),
            StockOperationType::from($request->validated('type')),
            $request->validated('quantity'),
            $request->validated('idempotency_key'),
        );

        return (new StockMovementResource($movement))->response()->setStatusCode(201);
    }
}
