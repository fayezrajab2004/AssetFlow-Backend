<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SpareParts\IndexSparePartsRequest;
use App\Http\Requests\SpareParts\StoreSparePartRequest;
use App\Http\Requests\SpareParts\UpdateSparePartRequest;
use App\Http\Resources\SpareParts\SparePartResource;
use App\Models\SparePart;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class SparePartController extends Controller
{
    public function index(IndexSparePartsRequest $request): AnonymousResourceCollection
    {
        $parts = SparePart::where('organization_id', $request->user()->organization_id);
        $search = $request->validated('search');

        if ($search !== null) {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $parts->where(fn (Builder $query) => $query
                ->whereRaw("code LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
        }

        return SparePartResource::collection($parts->orderByDesc('id')->get());
    }

    public function store(StoreSparePartRequest $request): JsonResponse
    {
        $part = new SparePart($request->safe()->except(['organization_id']));
        $part->organization_id = $request->user()->organization_id;

        try {
            $part->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        }

        return (new SparePartResource($part->refresh()))->response()->setStatusCode(201);
    }

    public function show(Request $request, int $sparePart): SparePartResource
    {
        abort_unless($request->user()->role === 'maintenance_manager', 403);

        return new SparePartResource(SparePart::where('organization_id', $request->user()->organization_id)
            ->findOrFail($sparePart));
    }

    public function update(UpdateSparePartRequest $request, int $sparePart): SparePartResource
    {
        $part = SparePart::where('organization_id', $request->user()->organization_id)->findOrFail($sparePart);

        try {
            $part->update($request->safe()->except(['organization_id']));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        }

        return new SparePartResource($part);
    }
}
