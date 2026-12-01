<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\ViewDashboardOverviewRequest;
use App\Models\Asset;
use App\Models\Issue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DashboardOverviewController extends Controller
{
    public function __invoke(ViewDashboardOverviewRequest $request): JsonResponse
    {
        $organizationId = $request->user()->organization_id;
        $workOrderCounts = DB::table('work_orders')
            ->where('organization_id', $organizationId)
            ->selectRaw("SUM(CASE WHEN status IN ('open', 'in_progress') THEN 1 ELSE 0 END) AS active_work_orders")
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_work_orders")
            ->first();

        return response()->json(['data' => [
            'total_assets' => Asset::query()
                ->where('organization_id', $organizationId)
                ->whereHas('site', fn (Builder $site) => $site
                    ->where('organization_id', $organizationId))
                ->count(),
            'total_issues' => Issue::query()
                ->where('organization_id', $organizationId)
                ->count(),
            'active_work_orders' => (int) $workOrderCounts->active_work_orders,
            'completed_work_orders' => (int) $workOrderCounts->completed_work_orders,
        ]]);
    }
}
