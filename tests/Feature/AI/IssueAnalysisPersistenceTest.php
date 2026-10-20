<?php

namespace Tests\Feature\AI;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\IssueAiAnalysis;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Services\AI\IssueAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use Mockery;
use Tests\TestCase;

class IssueAnalysisPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.gemini.api_key', 'test-api-key');
        config()->set('services.gemini.model', 'test-gemini-model');

        Http::preventStrayRequests();
    }

    public function test_successful_analysis_returns_200_and_saves_completed_result(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $result = $this->analysis();
        $this->fakeAnalysis($result);

        $response = $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertOk()
            ->assertJsonPath('message', 'Issue analyzed successfully.')
            ->assertJsonPath('data.issue_id', $issue->id)
            ->assertJsonPath('data.status', 'completed');

        $saved = $issue->aiAnalysis()->firstOrFail();
        $this->assertSame($saved->id, $response->json('data.id'));
        $this->assertSame($result['category'], $saved->category);
        $this->assertSame($result['severity'], $saved->severity);
        $this->assertSame($result['possible_causes'], $saved->possible_causes);
        $this->assertSame($result['suggested_checks'], $saved->suggested_checks);
        $this->assertInstanceOf(Carbon::class, $saved->analyzed_at);
        $this->assertNull($saved->error_message);
        $this->assertEqualsCanonicalizing([
            'id', 'issue_id', 'category', 'severity', 'possible_causes',
            'suggested_checks', 'status', 'analyzed_at',
        ], array_keys($response->json('data')));
        $response->assertJsonMissingPath('data.error_message')
            ->assertJsonMissingPath('data.created_at')
            ->assertJsonMissingPath('data.updated_at');
        $this->assertDatabaseCount('issue_ai_analyses', 1);
        Http::assertSentCount(1);
    }

    public function test_connection_failure_returns_503_and_saves_failed_record(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        Http::fake([
            'generativelanguage.googleapis.com/*' => fn () => throw new ConnectionException('Connection timed out.'),
        ]);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertStatus(503)
            ->assertJsonPath('message', 'AI analysis is temporarily unavailable. Please try again.');

        $this->assertSame('failed', $issue->aiAnalysis()->firstOrFail()->status);
        $this->assertDatabaseCount('issue_ai_analyses', 1);
    }

    public function test_first_gemini_failure_returns_503_and_saves_failed_record(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'provider secret'], 503),
        ]);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertStatus(503)
            ->assertJsonPath('message', 'AI analysis is temporarily unavailable. Please try again.');

        $saved = $issue->aiAnalysis()->firstOrFail();
        $this->assertSame('failed', $saved->status);
        $this->assertSame('AI analysis failed. Please try again.', $saved->error_message);
        $this->assertNull($saved->analyzed_at);
        $this->assertDatabaseCount('issue_ai_analyses', 1);
        Http::assertSentCount(1);
    }

    public function test_retry_after_failure_updates_the_same_record_to_completed(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $result = $this->analysis();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['error' => 'unavailable'], 503)
                ->push($this->geminiResponse($result)),
        ]);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertStatus(503);
        $failedId = $issue->aiAnalysis()->firstOrFail()->id;

        $this->postJson("/api/issues/{$issue->id}/analyze")
            ->assertOk()
            ->assertJsonPath('data.id', $failedId);

        $saved = $issue->aiAnalysis()->firstOrFail();
        $this->assertSame($failedId, $saved->id);
        $this->assertSame('completed', $saved->status);
        $this->assertSame($result['category'], $saved->category);
        $this->assertSame($result['severity'], $saved->severity);
        $this->assertSame($result['possible_causes'], $saved->possible_causes);
        $this->assertSame($result['suggested_checks'], $saved->suggested_checks);
        $this->assertInstanceOf(Carbon::class, $saved->analyzed_at);
        $this->assertNull($saved->error_message);
        $this->assertDatabaseCount('issue_ai_analyses', 1);
        Http::assertSentCount(2);
    }

    public function test_retry_after_completion_updates_the_existing_record(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $first = $this->analysis();
        $second = $this->analysis('electrical', 'high');
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiResponse($first))
                ->push($this->geminiResponse($second)),
        ]);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertOk();
        $originalId = $issue->aiAnalysis()->firstOrFail()->id;

        $this->postJson("/api/issues/{$issue->id}/analyze")
            ->assertOk()
            ->assertJsonPath('data.id', $originalId)
            ->assertJsonPath('data.category', 'electrical');

        $saved = $issue->aiAnalysis()->firstOrFail();
        $this->assertSame($originalId, $saved->id);
        $this->assertSame('completed', $saved->status);
        $this->assertSame($second['category'], $saved->category);
        $this->assertSame($second['severity'], $saved->severity);
        $this->assertSame($second['possible_causes'], $saved->possible_causes);
        $this->assertSame($second['suggested_checks'], $saved->suggested_checks);
        $this->assertDatabaseCount('issue_ai_analyses', 1);
        Http::assertSentCount(2);
    }

    public function test_failed_reanalysis_preserves_previous_completed_result(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $result = $this->analysis();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push($this->geminiResponse($result))
                ->push(['error' => 'provider secret'], 503),
        ]);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertOk();
        $before = $issue->aiAnalysis()->firstOrFail()->getRawOriginal();

        $this->postJson("/api/issues/{$issue->id}/analyze")
            ->assertStatus(503)
            ->assertJsonPath('message', 'AI analysis is temporarily unavailable. Please try again.');

        $this->assertSame($before, $issue->aiAnalysis()->firstOrFail()->getRawOriginal());
        $this->assertDatabaseCount('issue_ai_analyses', 1);
        Http::assertSentCount(2);
    }

    public function test_failure_does_not_overwrite_a_completion_between_read_and_write(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $failed = $issue->aiAnalysis()->create([
            'status' => 'failed',
            'error_message' => 'AI analysis failed. Please try again.',
        ]);
        $interleaved = false;
        IssueAiAnalysis::retrieved(function (IssueAiAnalysis $record) use ($failed, &$interleaved): void {
            if ($interleaved || $record->id !== $failed->id) {
                return;
            }

            $interleaved = true;
            DB::table('issue_ai_analyses')->where('id', $failed->id)->update([
                'status' => 'completed',
                'category' => 'mechanical',
                'severity' => 'medium',
                'possible_causes' => json_encode(['Worn bearing'], JSON_THROW_ON_ERROR),
                'suggested_checks' => json_encode(['Inspect bearing'], JSON_THROW_ON_ERROR),
                'analyzed_at' => now(),
                'error_message' => null,
            ]);
        });
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => 'unavailable'], 503),
        ]);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertStatus(503);

        $this->assertTrue($interleaved);
        $saved = $issue->aiAnalysis()->firstOrFail();
        $this->assertSame($failed->id, $saved->id);
        $this->assertSame('completed', $saved->status);
        $this->assertSame('mechanical', $saved->category);
        $this->assertSame(['Worn bearing'], $saved->possible_causes);
        $this->assertNull($saved->error_message);
        $this->assertDatabaseCount('issue_ai_analyses', 1);
    }

    public function test_invalid_gemini_response_is_a_safe_failure(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => '{provider secret: invalid json']]]],
                ],
            ]),
        ]);

        $response = $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertStatus(503)
            ->assertJsonPath('message', 'AI analysis is temporarily unavailable. Please try again.');

        $saved = $issue->aiAnalysis()->firstOrFail();
        $this->assertSame('failed', $saved->status);
        $this->assertSame('AI analysis failed. Please try again.', $saved->error_message);
        $this->assertStringNotContainsString('provider secret', $response->getContent());
        $this->assertStringNotContainsString('provider secret', $saved->error_message);
        Http::assertSentCount(1);
    }

    public function test_database_persistence_error_is_not_reported_as_gemini_failure(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $this->fakeAnalysis($this->analysis());
        DB::statement('DROP TABLE issue_ai_analyses');

        $response = $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertStatus(500);

        $this->assertNotSame(
            'AI analysis is temporarily unavailable. Please try again.',
            $response->json('message'),
        );
        Http::assertSentCount(1);
    }

    public function test_unexpected_service_exception_is_not_reported_as_gemini_failure(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $service = Mockery::mock(IssueAnalysisService::class);
        $service->shouldReceive('analyze')
            ->once()
            ->andThrow(new LogicException('Unexpected programming error.'));
        $this->app->instance(IssueAnalysisService::class, $service);
        Http::fake();
        $this->withoutExceptionHandling();

        try {
            $this->actingAs($manager, 'web')->postJson("/api/issues/{$issue->id}/analyze");
            $this->fail('Expected the programming error to propagate.');
        } catch (LogicException $exception) {
            $this->assertSame('Unexpected programming error.', $exception->getMessage());
        }

        $this->assertDatabaseCount('issue_ai_analyses', 0);
        Http::assertNothingSent();
    }

    public function test_successful_analysis_does_not_modify_issue_fields(): void
    {
        [$manager, $issue] = $this->makeManagerAndIssue();
        $original = $issue->only([
            'status', 'description', 'asset_id', 'organization_id', 'reported_by',
        ]);
        $this->fakeAnalysis($this->analysis());

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertOk();

        $this->assertSame($original, $issue->fresh()->only(array_keys($original)));
        Http::assertSentCount(1);
    }

    /** @return array{User, Issue} */
    private function makeManagerAndIssue(): array
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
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

        $issue = Issue::factory()->forReporter($reporter, $asset)->create();

        return [$manager, $issue];
    }

    private function analysis(string $category = 'mechanical', string $severity = 'medium'): array
    {
        return [
            'category' => $category,
            'severity' => $severity,
            'possible_causes' => ["{$category} cause"],
            'suggested_checks' => ["Check {$category} system"],
        ];
    }

    private function fakeAnalysis(array $analysis): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiResponse($analysis)),
        ]);
    }

    private function geminiResponse(array $analysis): array
    {
        return [
            'candidates' => [
                ['content' => ['parts' => [['text' => json_encode($analysis, JSON_THROW_ON_ERROR)]]]],
            ],
        ];
    }
}
