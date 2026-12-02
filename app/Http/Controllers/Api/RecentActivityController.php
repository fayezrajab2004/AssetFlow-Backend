<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Issue;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecentActivityController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'maintenance_manager', 403);

        $organizationId = $request->user()->organization_id;
        $activityLimit = 5;
        $assetInOrganization = fn ($asset) => $asset
            ->select(['id', 'name'])
            ->where('organization_id', $organizationId)
            ->whereHas('site', fn (Builder $site) => $site->where('organization_id', $organizationId));

        $issues = Issue::query()
            ->where('organization_id', $organizationId)
            ->whereNotNull('created_at')
            ->withWhereHas('asset', $assetInOrganization)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($activityLimit)
            ->get(['id', 'asset_id', 'created_at']);

        $workOrders = WorkOrder::query()
            ->where('organization_id', $organizationId)
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->withWhereHas('issue', fn ($issue) => $issue
                ->select(['id', 'asset_id'])
                ->where('organization_id', $organizationId)
                ->withWhereHas('asset', $assetInOrganization))
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit($activityLimit)
            ->get(['id', 'issue_id', 'completed_at']);

        $issueActivities = $issues->toBase()->map(fn (Issue $issue) => [
            'type' => 'issue_created',
            'id' => $issue->id,
            'issue_id' => $issue->id,
            'asset_id' => $issue->asset->id,
            'asset_name' => $issue->asset->name,
            'occurred_at' => $issue->created_at->toISOString(),
        ]);

        $workOrderActivities = $workOrders->toBase()->map(fn (WorkOrder $workOrder) => [
            'type' => 'work_order_completed',
            'id' => $workOrder->id,
            'issue_id' => $workOrder->issue->id,
            'asset_id' => $workOrder->issue->asset->id,
            'asset_name' => $workOrder->issue->asset->name,
            'occurred_at' => $workOrder->completed_at->toISOString(),
        ]);

        $activities = $issueActivities->concat($workOrderActivities)
            ->sortBy([['occurred_at', 'desc'], ['type', 'asc'], ['id', 'desc']])
            ->take($activityLimit)
            ->values();

        return response()->json(['data' => $activities]);
    }
}
