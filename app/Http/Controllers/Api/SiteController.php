<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sites\StoreSiteRequest;
use App\Http\Requests\Sites\UpdateSiteRequest;
use App\Http\Resources\Sites\SiteResource;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SiteController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;

        $site = Site::where('organization_id', $organizationId)
            ->orderBy('id', 'desc')
            ->get();

        return SiteResource::collection($site);
    }

    public function store(StoreSiteRequest $request): JsonResponse
    {
        $siteData = $request->validated();
        $siteData['organization_id'] = $request->user()->organization_id;

        $site = Site::create($siteData);

        return (new SiteResource($site))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $site): SiteResource
    {
        $organizationId = $request->user()->organization_id;

        $siteData = Site::where('organization_id', $organizationId)->findOrFail($site);

        return new SiteResource($siteData);
    }

    public function update(UpdateSiteRequest $request, int $site): SiteResource
    {
        $organizationId = $request->user()->organization_id;

        $siteData = Site::where('organization_id', $organizationId)->findOrFail($site);

        $siteData->update($request->validated());

        return new SiteResource($siteData);
    }
}
