<?php

namespace App\Http\Controllers\Api;

use App\Enums\IssueStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Issues\CreateIssueRequest;
use App\Http\Requests\Issues\ListIssuesRequest;
use App\Http\Requests\Issues\ListMyIssuesRequest;
use App\Http\Requests\Issues\ViewIssueRequest;
use App\Http\Resources\Issues\IssueResource;
use App\Models\Issue;
use App\Support\ServiceImpactCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class IssueController extends Controller
{
    public function index(ListIssuesRequest $request): AnonymousResourceCollection
    {
        $issues = $this->organizationIssues($request->user()->organization_id)
            ->orderByDesc('id')
            ->cursorPaginate($request->integer('per_page', 20))
            ->withQueryString();

        return IssueResource::collection($issues);
    }

    public function store(CreateIssueRequest $request): JsonResponse
    {
        $issue = new Issue($request->safe()->only(['asset_id', 'description']));
        $issue->organization_id = $request->user()->organization_id;
        $issue->reported_by = $request->user()->id;
        $issue->status = IssueStatus::Reported;
        $issue->save();
        $issue->load($this->relations());

        return (new IssueResource($issue))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(
        ViewIssueRequest $request,
        int $issue,
        ServiceImpactCalculator $impactCalculator,
    ): IssueResource {
        $organizationId = $request->user()->organization_id;
        $query = $this->organizationIssues($organizationId)
            ->whereHas('asset', fn (Builder $asset) => $asset
                ->where('organization_id', $organizationId));

        if ($request->user()->role === 'reporter') {
            $query->where('reported_by', $request->user()->id);
        }

        $issue = $query->findOrFail($issue);
        $issue->asset->load([
            'criticalServices' => fn (BelongsToMany $services) => $services
                ->where('critical_services.organization_id', $organizationId)
                ->select([
                    'critical_services.id',
                    'critical_services.name',
                    'critical_services.criticality',
                ])
                ->orderBy('critical_services.id'),
        ]);

        $impact = $impactCalculator->calculate($issue->asset->criticalServices);

        return (new IssueResource($issue))->withImpact([
            'level' => $impact['level'],
            'affected_services' => $impact['affected_services'],
        ]);
    }

    public function myIssues(ListMyIssuesRequest $request): AnonymousResourceCollection
    {
        $issues = $this->organizationIssues($request->user()->organization_id)
            ->where('reported_by', $request->user()->id)
            ->orderByDesc('id')
            ->cursorPaginate($request->integer('per_page', 20))
            ->withQueryString();

        return IssueResource::collection($issues);
    }

    private function organizationIssues(int $organizationId): Builder
    {
        return Issue::query()
            ->where('organization_id', $organizationId)
            ->with($this->relations());
    }

    /**
     * @return array<string, callable>
     */
    private function relations(): array
    {
        return [
            'asset' => fn ($query) => $query->select(['id', 'name', 'code']),
            'reporter' => fn ($query) => $query->select(['id', 'name']),
        ];
    }
}
