<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockTransfers\StoreStockTransferRequest;
use App\Http\Resources\StockTransfers\StockTransferResource;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;

class StockTransferController extends Controller
{
    public function store(StoreStockTransferRequest $request, InventoryService $inventory): JsonResponse
    {
        $transfer = $inventory->transfer(
            $request->user(),
            $request->validated('from_site_id'),
            $request->validated('to_site_id'),
            $request->validated('spare_part_id'),
            $request->validated('quantity'),
            $request->validated('idempotency_key'),
        );

        return (new StockTransferResource($transfer))->response()->setStatusCode(201);
    }
}
