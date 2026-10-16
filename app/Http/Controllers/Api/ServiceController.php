<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Services\StoreServiceRequest;
use App\Http\Requests\Services\UpdateServiceRequest;
use App\Http\Resources\Services\ServiceResource;
use App\Models\CriticalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

class ServiceController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $services = CriticalService::where('organization_id', $request->user()->organization_id)
            ->orderBy('id', 'desc')
            ->get();

        return ServiceResource::collection($services);
    }

    public function store(StoreServiceRequest $request): JsonResponse
    {
        $data = Arr::only($request->validated(), ['name', 'criticality', 'description']);
        $data['organization_id'] = $request->user()->organization_id;

        $service = CriticalService::create($data);

        return (new ServiceResource($service))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $service): ServiceResource
    {
        $service = CriticalService::where('organization_id', $request->user()->organization_id)
            ->findOrFail($service);

        return new ServiceResource($service);
    }

    public function update(UpdateServiceRequest $request, int $service): ServiceResource
    {
        $service = CriticalService::where('organization_id', $request->user()->organization_id)
            ->findOrFail($service);

        $service->update(Arr::only($request->validated(), ['name', 'criticality', 'description']));

        return new ServiceResource($service);
    }
}
