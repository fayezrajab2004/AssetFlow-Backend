<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkOrders\AssignTechnicianRequest;
use App\Http\Requests\WorkOrders\StoreWorkOrderRequest;
use App\Http\Resources\WorkOrders\WorkOrderResource;
use App\Models\Issue;
use App\Models\WorkOrder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class WorkOrderController extends Controller
{


    public function index(Request $request): AnonymousResourceCollection
    {

        abort_unless(
            $request->user()->role === 'maintenance_manager',
            403
        );
        $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string'],
        ]);

        $workOrders = WorkOrder::query()
            ->where('organization_id', $request->user()->organization_id)
            ->with([
                'issue' => fn($query) => $query
                    ->where('organization_id', $request->user()->organization_id),
                'issue.asset' => fn($query) => $query
                    ->where('organization_id', $request->user()->organization_id),
            ])
            ->orderByDesc('id')
            ->cursorPaginate($request->integer('per_page', 20))
            ->withQueryString();

        return WorkOrderResource::collection($workOrders);
    }

    public function store(StoreWorkOrderRequest $request)
    {
        $user = $request->user();

        $issue = Issue::query()
            ->where('organization_id', $user->organization_id)
            ->findOrFail($request->integer('issue_id'));

        if (WorkOrder::where('issue_id', $issue->id)->exists()) {
            return response()->json([
                'message' => 'A work order already exists for this issue.',
            ], 409);
        }

        try {
            $workOrder = WorkOrder::create([
                'organization_id' => $user->organization_id,
                'issue_id' => $issue->id,
                'created_by' => $user->id,
                'status' => 'open',
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            return response()->json([
                'message' => 'A work order already exists for this issue.',
            ], 409);
        }

        return (new WorkOrderResource($workOrder))
            ->response()
            ->setStatusCode(201);
    }

    public function assign(
        AssignTechnicianRequest $request,
        int $id
    ): WorkOrderResource|JsonResponse {
        $user = $request->user();

        return DB::transaction(function () use ($request, $user, $id) {
            $workOrder = WorkOrder::query()
                ->where('organization_id', $user->organization_id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($workOrder->status !== 'open') {
                return response()->json([
                    'message' => 'Technician assignment is only allowed for open work orders.',
                ], 409);
            }

            $workOrder->update([
                'assigned_to' => $request->integer('technician_id'),
            ]);

            return new WorkOrderResource($workOrder);
        });
    }
}
