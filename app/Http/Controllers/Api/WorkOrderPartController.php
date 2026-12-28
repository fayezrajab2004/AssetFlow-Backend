<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkOrders\ConsumeWorkOrderPartRequest;
use App\Http\Resources\WorkOrders\WorkOrderPartResource;
use App\Models\Asset;
use App\Models\Issue;
use App\Models\SparePart;
use App\Models\WorkOrder;
use App\Models\WorkOrderPart;
use App\Services\InventoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class WorkOrderPartController extends Controller
{
    public function store(ConsumeWorkOrderPartRequest $request, int $workOrder, InventoryService $inventory): JsonResponse
    {
        $actor = $request->user();
        $organizationId = (int) $actor->organization_id;
        $data = $request->validated();

        [$part, $replayed] = DB::transaction(function () use ($actor, $organizationId, $workOrder, $data, $inventory): array {
            $order = WorkOrder::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->findOrFail($workOrder);

            abort_unless((int) $order->assigned_to === (int) $actor->id, 403);

            $issue = Issue::query()
                ->where('organization_id', $organizationId)
                ->findOrFail($order->issue_id);
            $asset = Asset::query()
                ->where('organization_id', $organizationId)
                ->whereHas('site', fn (Builder $site) => $site->where('organization_id', $organizationId))
                ->lockForUpdate()
                ->findOrFail($issue->asset_id);
            $sparePart = SparePart::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->findOrFail($data['spare_part_id']);

            $result = $inventory->deductForWorkOrder(
                $actor,
                $order,
                (int) $asset->site_id,
                (int) $sparePart->id,
                (int) $data['quantity'],
                $data['idempotency_key'],
            );
            $movement = $result['movement'];

            if ($result['replayed']) {
                $part = WorkOrderPart::query()
                    ->where('organization_id', $organizationId)
                    ->where('work_order_id', $order->id)
                    ->where('stock_movement_id', $movement->id)
                    ->first();
                abort_unless($part !== null, 409, 'The original consumption record is missing.');
            } else {
                $part = WorkOrderPart::create([
                    'organization_id' => $organizationId,
                    'work_order_id' => $order->id,
                    'stock_movement_id' => $movement->id,
                    'site_id' => $movement->site_id,
                    'spare_part_id' => $movement->spare_part_id,
                    'quantity' => $data['quantity'],
                    'unit_cost_snapshot' => $sparePart->reference_unit_cost,
                ]);
            }

            return [$part, (bool) $result['replayed']];
        });

        $part->load([
            'sparePart' => fn ($query) => $query->where('organization_id', $organizationId),
            'stockMovement' => fn ($query) => $query->where('organization_id', $organizationId),
        ]);

        return (new WorkOrderPartResource($part))
            ->additional(['replayed' => $replayed])
            ->response()
            ->setStatusCode($replayed ? 200 : 201);
    }
}
