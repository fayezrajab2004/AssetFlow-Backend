<?php

namespace Tests\Feature\AI;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\IssueAiAnalysis;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class IssueAiAnalysisDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_has_one_ai_analysis_and_analysis_belongs_to_issue(): void
    {
        $issue = $this->makeIssue();
        $analysis = $issue->aiAnalysis()->create(['status' => 'completed']);

        $this->assertInstanceOf(HasOne::class, $issue->aiAnalysis());
        $this->assertInstanceOf(BelongsTo::class, $analysis->issue());
        $this->assertTrue($issue->fresh()->aiAnalysis->is($analysis));
        $this->assertTrue($analysis->fresh()->issue->is($issue));
    }

    public function test_issue_id_is_unique_across_ai_analyses(): void
    {
        $issue = $this->makeIssue();
        $issue->aiAnalysis()->create();

        $this->expectException(QueryException::class);

        IssueAiAnalysis::create(['issue_id' => $issue->id]);
    }

    public function test_deleting_issue_cascades_to_its_ai_analysis(): void
    {
        $issue = $this->makeIssue();
        $analysis = $issue->aiAnalysis()->create();

        $issue->delete();

        $this->assertDatabaseMissing('issue_ai_analyses', ['id' => $analysis->id]);
    }

    public function test_json_fields_are_cast_to_arrays_after_reloading(): void
    {
        $issue = $this->makeIssue();
        $causes = ['Loose bearing', 'Worn belt'];
        $checks = ['Inspect bearing', 'Check belt tension'];

        $analysis = $issue->aiAnalysis()->create([
            'possible_causes' => $causes,
            'suggested_checks' => $checks,
        ])->fresh();

        $this->assertSame($causes, $analysis->possible_causes);
        $this->assertSame($checks, $analysis->suggested_checks);
    }

    public function test_analyzed_at_is_cast_to_datetime_after_reloading(): void
    {
        $issue = $this->makeIssue();
        $analyzedAt = Carbon::parse('2026-10-19 12:34:56');

        $analysis = $issue->aiAnalysis()->create(['analyzed_at' => $analyzedAt])->fresh();

        $this->assertInstanceOf(Carbon::class, $analysis->analyzed_at);
        $this->assertSame('2026-10-19 12:34:56', $analysis->analyzed_at->format('Y-m-d H:i:s'));
    }

    public function test_analysis_fields_are_nullable_and_status_defaults_to_failed(): void
    {
        $analysis = $this->makeIssue()->aiAnalysis()->create()->fresh();

        foreach (['category', 'severity', 'possible_causes', 'suggested_checks', 'analyzed_at', 'error_message'] as $field) {
            $this->assertNull($analysis->{$field});
        }

        $this->assertSame('failed', $analysis->status);
    }

    private function makeIssue(): Issue
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        $reporter = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'reporter',
            'status' => 'active',
        ]);

        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Site '.uniqid(),
        ]);

        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Asset '.uniqid(),
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $organization->id;
        $asset->save();

        return Issue::factory()->forReporter($reporter, $asset)->create();
    }
}
