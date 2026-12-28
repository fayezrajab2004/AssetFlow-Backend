<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkOrders\AssignTechnicianRequest;
use App\Http\Requests\WorkOrders\StoreWorkOrderRequest;
use App\Http\Resources\WorkOrders\MaintenanceHistoryResource;
use App\Http\Resources\WorkOrders\WorkOrderResource;
use App\Models\Asset;
use App\Models\Issue;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class WorkOrderController extends Controller
{
    public function assetMaintenanceHistory(Request $request, int $asset): AnonymousResourceCollection
    {
        abort_unless($request->user()->role === 'maintenance_manager', 403);

        $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string'],
        ]);

        $organizationId = $request->user()->organization_id;
        $assetRecord = Asset::query()
            ->where('organization_id', $organizationId)
            ->whereHas('site', fn (Builder $site) => $site
                ->where('organization_id', $organizationId))
            ->findOrFail($asset);

        // A non-null sort key keeps historical completed rows with no completed_at cursor-safe.
        $orders = WorkOrder::query()
            ->fromSub(
                DB::table('work_orders')
                    ->select('work_orders.*')
                    ->selectRaw("COALESCE(completed_at, '1970-01-01 00:00:00') as completed_sort_at"),
                'work_orders',
            )
            ->where('organization_id', $organizationId)
            ->where('status', 'completed')
            ->whereHas('issue', fn (Builder $issue) => $issue
                ->where('organization_id', $organizationId)
                ->where('asset_id', $assetRecord->id))
            ->with([
                'technician' => fn ($technician) => $technician
                    ->where('organization_id', $organizationId)
                    ->select(['id', 'name']),
                'parts' => fn ($query) => $query->where('organization_id', $organizationId)->orderBy('id'),
                'parts.sparePart' => fn ($query) => $query->where('organization_id', $organizationId),
                'parts.stockMovement' => fn ($query) => $query->where('organization_id', $organizationId),
            ])
            ->orderByDesc('completed_sort_at')
            ->orderByDesc('id')
            ->cursorPaginate($request->integer('per_page', 20))
            ->withQueryString();

        return MaintenanceHistoryResource::collection($orders);
    }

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
                'issue' => fn ($query) => $query
                    ->where('organization_id', $request->user()->organization_id),
                'issue.asset' => fn ($query) => $query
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
                'maintenance_type' => $request->validated('maintenance_type', 'internal'),
                ...($request->validated('maintenance_type', 'internal') === 'external'
                    ? $request->safe()->only([
                        'external_provider_name',
                        'external_provider_contact',
                        'external_reason',
                        'external_service_cost',
                    ]) : []),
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

    public function assign(AssignTechnicianRequest $request, int $id): WorkOrderResource|JsonResponse
    {
        $user = $request->user();

        return DB::transaction(function () use ($request, $user, $id) {
            $workOrder = WorkOrder::query()
                ->where('organization_id', $user->organization_id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($workOrder->maintenance_type === 'external') {
                return response()->json([
                    'message' => 'External work orders cannot be assigned to technicians.',
                ], 409);
            }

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
