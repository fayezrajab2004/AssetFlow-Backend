<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkOrders\UpdateExternalWorkOrderRequest;
use App\Http\Resources\WorkOrders\WorkOrderResource;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExternalWorkOrderController extends Controller
{
    public function update(UpdateExternalWorkOrderRequest $request, int $workOrder): WorkOrderResource
    {
        $changes = $request->validated();

        if ($changes === []) {
            throw ValidationException::withMessages([
                'external' => 'Provide an external work order field or status.',
            ]);
        }

        $order = DB::transaction(function () use ($request, $workOrder, $changes): WorkOrder {
            $order = WorkOrder::query()
                ->where('organization_id', $request->user()->organization_id)
                ->lockForUpdate()
                ->findOrFail($workOrder);

            abort_unless($order->maintenance_type === 'external', 409,
                'Only external work orders can use this endpoint.');
            abort_unless($order->assigned_to === null, 409,
                'External work orders cannot have an assigned technician.');
            abort_unless($order->status !== 'completed', 409,
                'Completed work orders cannot be changed.');

            $targetStatus = $changes['status'] ?? null;
            unset($changes['status']);

            if ($targetStatus === 'in_progress') {
                abort_unless($order->status === 'open', 409,
                    'Only an open work order can be started.');
                $order->status = 'in_progress';
                $order->started_at = now();
            } elseif ($targetStatus === 'completed') {
                abort_unless($order->status === 'in_progress', 409,
                    'Only an in-progress work order can be completed.');
                $order->status = 'completed';
                $order->completed_at = now();
            }

            $order->fill($changes);
            $order->save();

            return $order;
        });

        return new WorkOrderResource($order);
    }
}
