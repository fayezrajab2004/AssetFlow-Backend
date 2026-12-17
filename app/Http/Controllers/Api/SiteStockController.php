<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SiteStocks\UpdateSiteStockRequest;
use App\Http\Resources\SiteStocks\SiteStockResource;
use App\Models\Site;
use App\Models\SiteStock;
use App\Models\SparePart;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SiteStockController extends Controller
{
    public function index(Request $request, int $site): AnonymousResourceCollection
    {
        abort_unless($request->user()->role === 'maintenance_manager', 403);

        $organizationId = $request->user()->organization_id;
        $siteRecord = Site::where('organization_id', $organizationId)->findOrFail($site);

        $stocks = SparePart::where('organization_id', $organizationId)
            ->with(['siteStocks' => fn (HasMany $stocks) => $stocks
                ->where('organization_id', $organizationId)
                ->where('site_id', $siteRecord->id)])
            ->orderBy('id')
            ->get()
            ->map(function (SparePart $part) use ($organizationId, $siteRecord): SiteStock {
                $stock = $part->siteStocks->first() ?? new SiteStock([
                    'organization_id' => $organizationId,
                    'site_id' => $siteRecord->id,
                    'spare_part_id' => $part->id,
                ]);

                return $stock->setRelation('sparePart', $part);
            });

        return SiteStockResource::collection($stocks);
    }

    public function update(UpdateSiteStockRequest $request, int $site, int $sparePart): JsonResponse
    {
        $organizationId = $request->user()->organization_id;
        $siteRecord = Site::where('organization_id', $organizationId)->findOrFail($site);
        $part = SparePart::where('organization_id', $organizationId)->findOrFail($sparePart);

        try {
            $stock = $siteRecord->siteStocks()->updateOrCreate([
                'organization_id' => $organizationId,
                'spare_part_id' => $part->id,
            ], [
                'minimum_stock_level' => $request->integer('minimum_stock_level'),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A conflicting row outside this organization must stay inaccessible.
            abort(404);
        }

        return (new SiteStockResource($stock->setRelation('sparePart', $part)))
            ->response()->setStatusCode(200);
    }
}
