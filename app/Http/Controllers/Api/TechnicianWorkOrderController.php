<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkOrders\ListTechnicianWorkOrdersRequest;
use App\Http\Requests\WorkOrders\UpdateWorkOrderNotesRequest;
use App\Http\Requests\WorkOrders\UpdateWorkOrderStatusRequest;
use App\Http\Requests\WorkOrders\ViewTechnicianWorkOrderRequest;
use App\Http\Resources\WorkOrders\WorkOrderResource;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TechnicianWorkOrderController extends Controller
{
    public function index(ListTechnicianWorkOrdersRequest $request): AnonymousResourceCollection
    {
        $orders = $this->assignedOrders($request->user())
            ->orderByDesc('id')
            ->cursorPaginate($request->integer('per_page', 20))
            ->withQueryString();

        return WorkOrderResource::collection($orders);
    }

    public function show(ViewTechnicianWorkOrderRequest $request, int $workOrder): WorkOrderResource
    {
        $user = $request->user();
        $orders = WorkOrder::query()
            ->where('organization_id', $user->organization_id);

        if ($user->role === 'technician') {
            $orders->where('assigned_to', $user->id);
        }

        $order = $orders->with([
            'issue' => fn ($query) => $query->where('organization_id', $user->organization_id),
            'issue.asset' => fn ($query) => $query->where('organization_id', $user->organization_id),
            'parts' => fn ($query) => $query->where('organization_id', $user->organization_id)->orderBy('id'),
            'parts.sparePart' => fn ($query) => $query->where('organization_id', $user->organization_id),
            'parts.stockMovement' => fn ($query) => $query->where('organization_id', $user->organization_id),
        ])->findOrFail($workOrder);

        return new WorkOrderResource($order);
    }

    public function updateNotes(UpdateWorkOrderNotesRequest $request, int $workOrder): WorkOrderResource
    {
        $notes = $request->safe()->only(['diagnosis', 'repair_notes']);

        if ($notes === []) {
            throw ValidationException::withMessages([
                'notes' => 'Provide diagnosis or repair_notes.',
            ]);
        }

        $order = DB::transaction(function () use ($request, $workOrder, $notes): WorkOrder {
            $order = $this->assignedOrders($request->user())
                ->lockForUpdate()
                ->findOrFail($workOrder);

            abort_unless($order->getRawOriginal('status') === 'in_progress', 409,
                'Notes can only be changed while work is in progress.');

            foreach ($notes as $field => $value) {
                $order->{$field} = $value;
            }

            $order->save();

            return $order;
        });

        return new WorkOrderResource($order);
    }

    public function updateStatus(UpdateWorkOrderStatusRequest $request, int $workOrder): WorkOrderResource
    {
        $targetStatus = $request->validated('status');

        $order = DB::transaction(function () use ($request, $workOrder, $targetStatus): WorkOrder {
            $order = $this->assignedOrders($request->user())
                ->lockForUpdate()
                ->findOrFail($workOrder);

            $currentStatus = $order->getRawOriginal('status');

            if ($targetStatus === 'in_progress') {
                abort_unless($currentStatus === 'open', 409,
                    'Only an open work order can be started.');

                $order->status = 'in_progress';
                $order->started_at = now();
            } else {
                abort_unless($currentStatus === 'in_progress', 409,
                    'Only an in-progress work order can be completed.');

                if (trim((string) $order->diagnosis) === '' || trim((string) $order->repair_notes) === '') {
                    throw ValidationException::withMessages([
                        'status' => 'Diagnosis and repair notes are required before completion.',
                    ]);
                }

                $order->status = 'completed';
                $order->completed_at = now();
            }

            $order->save();

            return $order;
        });

        return new WorkOrderResource($order);
    }

    private function assignedOrders(User $user): Builder
    {
        return WorkOrder::query()
            ->where('organization_id', $user->organization_id)
            ->where('assigned_to', $user->id);
    }
}
