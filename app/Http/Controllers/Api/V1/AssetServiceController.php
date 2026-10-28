<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assets\LinkAssetServiceRequest;
use App\Http\Resources\Assets\AssetResource;
use App\Models\Asset;
use App\Models\CriticalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AssetServiceController extends Controller
{
    public function store(
        LinkAssetServiceRequest $request,
        int $asset,
    ): JsonResponse {
        $asset = $this->findAsset($request, $asset);

        $service = $this->findService(
            $request,
            (int) $request->validated('service_id'),
        );

        $inserted = $asset->criticalServices()
            ->newPivotStatement()
            ->insertOrIgnore([
                'asset_id' => $asset->getKey(),
                'service_id' => $service->getKey(),
            ]);

        if ($inserted === 0) {
            return response()->json([
                'message' => 'This service is already linked to the asset.',
            ], Response::HTTP_CONFLICT);
        }
        $asset->load(['site', 'criticalServices']);

        return (new AssetResource($asset))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function destroy(
        Request $request,
        int $asset,
        int $service,
    ): Response {
        $this->ensureMaintenanceManager($request);

        $asset = $this->findAsset($request, $asset);
        $service = $this->findService($request, $service);

        $asset->criticalServices()->detach($service->getKey());

        return response()->noContent();
    }

    private function findAsset(Request $request, int $assetId): Asset
    {
        return Asset::query()
            ->where('organization_id', $this->organizationId($request))
            ->findOrFail($assetId);
    }

    private function findService(
        Request $request,
        int $serviceId,
    ): CriticalService {
        return CriticalService::query()
            ->where('organization_id', $this->organizationId($request))
            ->findOrFail($serviceId);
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
