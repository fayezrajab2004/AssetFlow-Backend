<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Issues\UpdateIssueSeverityRequest;
use App\Models\Issue;
use Illuminate\Http\JsonResponse;

class IssueSeverityController extends Controller
{
    public function update(
        UpdateIssueSeverityRequest $request,
        int $issue
    ): JsonResponse {
        $organizationId = $request->user()->organization_id;

        $issueRecord = Issue::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($issue);

        $manualSeverity = $request->validated('manual_severity');

        $issueRecord->manual_severity = $manualSeverity;
        $issueRecord->save();

        return response()->json([
            'message' => 'Issue severity updated successfully.',
            'data' => [
                'issue_id' => $issueRecord->id,
                'manual_severity' => $issueRecord->manual_severity,
            ],
        ]);
    }
}
