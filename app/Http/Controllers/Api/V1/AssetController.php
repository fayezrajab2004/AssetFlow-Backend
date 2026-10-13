<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assets\StoreAssetRequest;
use App\Http\Requests\Assets\UpdateAssetRequest;
use App\Http\Resources\Assets\AssetResource;
use App\Models\Asset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class AssetController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->ensureMaintenanceManager($request);

        $assets = Asset::query()
            ->where('organization_id', $this->organizationId($request))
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
        $this->ensureMaintenanceManager($request);

        $asset = $this->findAsset($request, $asset);
        $asset->load(['site', 'criticalServices']);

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

    private function ensureMaintenanceManager(Request $request): void
    {
        abort_unless(
            $request->user()?->role === 'maintenance_manager',
            Response::HTTP_FORBIDDEN,
        );
    }

    private function organizationId(Request $request): int
    {
        return (int) $request->user()->organization_id;
    }
}
