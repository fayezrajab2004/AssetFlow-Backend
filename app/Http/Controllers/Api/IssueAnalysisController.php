<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Issues\AnalyzeIssueRequest;
use App\Models\Issue;
use App\Models\IssueAiAnalysis;
use App\Services\AI\IssueAnalysisService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use JsonException;
use UnexpectedValueException;

class IssueAnalysisController extends Controller
{
    public function analyze(
        AnalyzeIssueRequest $request,
        int $issue,
        IssueAnalysisService $analysisService
    ): JsonResponse {
        $organizationId = $request->user()->organization_id;

        $issueRecord = Issue::query()
            ->where('organization_id', $organizationId)
            ->findOrFail($issue);

        try {
            $analysis = $analysisService->analyze($issueRecord->description);
        } catch (ConnectionException|RequestException|JsonException|UnexpectedValueException $exception) {
            report($exception);

            IssueAiAnalysis::firstOrCreate(
                ['issue_id' => $issueRecord->id],
                [
                    'status' => 'failed',
                    'error_message' => 'AI analysis failed. Please try again.',
                ],
            );

            IssueAiAnalysis::query()
                ->where('issue_id', $issueRecord->id)
                ->where('status', '!=', 'completed')
                ->update([
                    'status' => 'failed',
                    'error_message' => 'AI analysis failed. Please try again.',
                ]);

            return response()->json([
                'message' => 'AI analysis is temporarily unavailable. Please try again.',
            ], 503);
        }

        $savedAnalysis = IssueAiAnalysis::updateOrCreate(
            ['issue_id' => $issueRecord->id],
            [
                'category' => $analysis['category'],
                'severity' => $analysis['severity'],
                'possible_causes' => $analysis['possible_causes'],
                'suggested_checks' => $analysis['suggested_checks'],
                'status' => 'completed',
                'analyzed_at' => now(),
                'error_message' => null,
            ]
        );

        return response()->json([
            'message' => 'Issue analyzed successfully.',
            'data' => [
                'id' => $savedAnalysis->id,
                'issue_id' => $savedAnalysis->issue_id,
                'category' => $savedAnalysis->category,
                'severity' => $savedAnalysis->severity,
                'possible_causes' => $savedAnalysis->possible_causes,
                'suggested_checks' => $savedAnalysis->suggested_checks,
                'status' => $savedAnalysis->status,
                'analyzed_at' => $savedAnalysis->analyzed_at?->toISOString(),
            ],
        ]);
    }
}
