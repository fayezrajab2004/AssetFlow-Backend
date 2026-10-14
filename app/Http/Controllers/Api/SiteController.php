<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sites\StoreSiteRequest;
use App\Http\Requests\Sites\UpdateSiteRequest;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    public function index(Request $request)
    {
        $organizationId = $request->user()->organization_id;

        $site = Site::where('organization_id', $organizationId)
            ->orderBy('id', 'desc')
            ->get();

        return response()->json($site);
    }

    public function store(StoreSiteRequest $request): JsonResponse
    {
        $siteData = $request->validated();
        $siteData['organization_id'] = $request->user()->organization_id;

        $site = Site::create($siteData);

        return response()->json($site, 201);
    }

    public function show(Request $request, int $site): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $siteData = Site::where('organization_id', $organizationId)->findOrFail($site);

        return response()->json($siteData);
    }

    public function update(UpdateSiteRequest $request, int $site): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $siteData = Site::where('organization_id', $organizationId)->findOrFail($site);

        $siteData->update($request->validated());

        return response()->json($siteData);
    }
}
