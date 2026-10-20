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
use Illuminate\Database\Eloquent\Builder;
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

    public function show(ViewIssueRequest $request, int $issue): IssueResource
    {
        $query = $this->organizationIssues($request->user()->organization_id);

        if ($request->user()->role === 'reporter') {
            $query->where('reported_by', $request->user()->id);
        }

        return new IssueResource($query->findOrFail($issue));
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
