<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assets\StoreAssetRequest;
use App\Http\Requests\Assets\UpdateAssetRequest;
use App\Http\Resources\Assets\AssetResource;
use App\Models\Asset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class AssetController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->ensureAssetReader($request);

        $assets = $this->organizationAssets($request)
            ->orderBy('id')
            ->get();

        return AssetResource::collection($assets);
    }

    public function store(StoreAssetRequest $request): JsonResponse
    {
        $asset = new Asset($request->validated());
        $asset->organization_id = $this->organizationId($request);
        $asset->save();

        return (new AssetResource($asset))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Request $request, int $asset): AssetResource
    {
        if ($request->user()->role !== 'technician') {
            $this->ensureAssetReader($request);
        }

        $asset = $this->organizationAssets($request)->findOrFail($asset);

        if ($request->user()->role === 'technician') {
            $organizationId = $this->organizationId($request);
            $orders = $asset->workOrders()
                ->where('issues.organization_id', $organizationId)
                ->where('work_orders.organization_id', $organizationId);

            abort_unless((clone $orders)
                ->where('work_orders.assigned_to', $request->user()->id)
                ->where('work_orders.status', '!=', 'completed')
                ->exists(), Response::HTTP_FORBIDDEN);

            $asset->setRelation('workOrders', $orders
                ->where('work_orders.status', 'completed')
                ->orderByDesc('work_orders.completed_at')
                ->orderByDesc('work_orders.id')
                ->limit(5)
                ->with('issue:id,description')
                ->get([
                    'work_orders.id',
                    'work_orders.issue_id',
                    'work_orders.completed_at',
                    'work_orders.maintenance_type',
                    'work_orders.repair_notes',
                ]));
        }
        $asset->load([
            'site',
            'criticalServices' => fn (BelongsToMany $services) => $services
                ->where('critical_services.organization_id', $this->organizationId($request)),
        ]);

        return new AssetResource($asset);
    }

    public function update(
        UpdateAssetRequest $request,
        int $asset,
    ): AssetResource {
        $asset = $this->findAsset($request, $asset);
        $asset->update($request->validated());
        $asset->load(['site', 'criticalServices']);

        return new AssetResource($asset);
    }

    private function findAsset(Request $request, int $assetId): Asset
    {
        return Asset::query()
            ->where('organization_id', $this->organizationId($request))
            ->findOrFail($assetId);
    }

    private function organizationAssets(Request $request): Builder
    {
        $organizationId = $this->organizationId($request);

        return Asset::query()
            ->where('organization_id', $organizationId)
            ->whereHas('site', fn (Builder $site) => $site
                ->where('organization_id', $organizationId));
    }

    private function ensureAssetReader(Request $request): void
    {
        abort_unless(
            in_array($request->user()?->role, ['maintenance_manager', 'reporter'], true),
            Response::HTTP_FORBIDDEN,
        );
    }

    private function organizationId(Request $request): int
    {
        return (int) $request->user()->organization_id;
    }
}
