<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Services\StoreServiceRequest;
use App\Http\Requests\Services\UpdateServiceRequest;
use App\Models\CriticalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ServiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $services = CriticalService::where('organization_id', $request->user()->organization_id)
            ->orderBy('id', 'desc')
            ->get();

        return response()->json($services);
    }

    public function store(StoreServiceRequest $request): JsonResponse
    {
        $data = Arr::only($request->validated(), ['name', 'criticality', 'description']);
        $data['organization_id'] = $request->user()->organization_id;

        $service = CriticalService::create($data);

        return response()->json($service, 201);
    }

    public function show(Request $request, int $service): JsonResponse
    {
        $service = CriticalService::where('organization_id', $request->user()->organization_id)
            ->findOrFail($service);

        return response()->json($service);
    }

    public function update(UpdateServiceRequest $request, int $service): JsonResponse
    {
        $service = CriticalService::where('organization_id', $request->user()->organization_id)
            ->findOrFail($service);

        $service->update(Arr::only($request->validated(), ['name', 'criticality', 'description']));

        return response()->json($service);
    }
}
