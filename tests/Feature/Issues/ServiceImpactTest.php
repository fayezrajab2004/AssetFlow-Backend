<?php

namespace Tests\Feature\Issues;

use App\Models\Asset;
use App\Models\CriticalService;
use App\Models\Issue;
use App\Models\IssueAiAnalysis;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Support\ServiceImpactCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ServiceImpactTest extends TestCase
{
    use RefreshDatabase;

    public function test_details_include_all_affected_services_and_highest_impact(): void
    {
        [$manager, $reporter, $asset, $issue] = $this->makeContext();
        $normal = $this->makeService($manager->organization_id, 'Lighting', 'normal');
        $important = $this->makeService($manager->organization_id, 'Elevators', 'important');
        $critical = $this->makeService($manager->organization_id, 'Water Supply', 'critical');
        $asset->criticalServices()->attach([$normal->id, $important->id, $critical->id]);

        $this->actingAs($manager, 'web')
            ->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $issue->id)
            ->assertJsonPath('data.asset.id', $asset->id)
            ->assertJsonPath('data.reporter.id', $reporter->id)
            ->assertJsonPath('data.impact.level', 'high')
            ->assertJsonCount(3, 'data.impact.affected_services')
            ->assertJsonPath('data.impact.affected_services.0.id', $normal->id)
            ->assertJsonPath('data.impact.affected_services.1.criticality', 'important')
            ->assertJsonPath('data.impact.affected_services.2.name', 'Water Supply')
            ->assertJsonMissingPath('data.impact.decisive_service');
    }

    public function test_impact_is_recomputed_after_link_or_criticality_changes(): void
    {
        [$manager, , $asset, $issue] = $this->makeContext();
        $path = "/api/issues/{$issue->id}";
        $this->actingAs($manager, 'web');

        $this->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'unknown')
            ->assertJsonCount(0, 'data.impact.affected_services')
            ->assertJsonPath('data.priority.level', null)
            ->assertJsonPath('data.priority.severity_used', null)
            ->assertJsonPath('data.priority.severity_source', null)
            ->assertJsonPath('data.priority.reason', 'Priority cannot be calculated because the impact is unknown.');

        $service = $this->makeService($manager->organization_id, 'Cooling', 'normal');
        $asset->criticalServices()->attach($service->id);
        $this->getJson($path)->assertJsonPath('data.impact.level', 'low');

        $service->criticality = 'important';
        $service->save();
        $this->getJson($path)->assertJsonPath('data.impact.level', 'medium');

        $critical = $this->makeService($manager->organization_id, 'Emergency Power', 'critical');
        $asset->criticalServices()->attach($critical->id);
        $this->getJson($path)->assertJsonPath('data.impact.level', 'high');

        $asset->criticalServices()->detach($critical->id);
        $this->getJson($path)->assertJsonPath('data.impact.level', 'medium');

        $asset->criticalServices()->detach($service->id);
        $this->getJson($path)->assertJsonPath('data.impact.level', 'unknown');
    }

    public function test_foreign_issues_and_services_are_not_exposed(): void
    {
        [$manager, $reporter, $asset, $issue] = $this->makeContext();
        [, , $foreignAsset, $foreignIssue] = $this->makeContext();
        $foreignService = $this->makeService($foreignIssue->organization_id, 'Foreign Service', 'critical');

        DB::table('asset_service')->insert([
            'asset_id' => $asset->id,
            'service_id' => $foreignService->id,
        ]);

        $this->actingAs($manager, 'web')
            ->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'unknown')
            ->assertJsonCount(0, 'data.impact.affected_services')
            ->assertJsonMissing(['name' => 'Foreign Service']);

        $this->getJson("/api/issues/{$foreignIssue->id}")->assertNotFound();

        $inconsistentIssueId = DB::table('issues')->insertGetId([
            'organization_id' => $manager->organization_id,
            'asset_id' => $foreignAsset->id,
            'reported_by' => $reporter->id,
            'description' => 'This issue must not reveal a foreign asset.',
            'status' => 'reported',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson("/api/issues/{$inconsistentIssueId}")->assertNotFound();
    }

    public function test_invalid_criticality_does_not_invent_an_impact_level(): void
    {
        [$manager, , $asset, $issue] = $this->makeContext();
        $valid = $this->makeService($manager->organization_id, 'Power', 'critical');
        $invalid = $this->makeService($manager->organization_id, 'Unknown Service', 'unexpected');
        $asset->criticalServices()->attach([$valid->id, $invalid->id]);

        $this->actingAs($manager, 'web')
            ->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'unknown')
            ->assertJsonCount(2, 'data.impact.affected_services');
    }

    public function test_details_query_count_stays_bounded_with_many_services(): void
    {
        [$manager, , $asset, $issue] = $this->makeContext();

        foreach (range(1, 10) as $number) {
            $service = $this->makeService(
                $manager->organization_id,
                "Service {$number}",
                'normal',
            );
            $asset->criticalServices()->attach($service->id);
        }

        $this->actingAs($manager, 'web');
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonCount(10, 'data.impact.affected_services');

        $selectQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query) => str_starts_with(
                strtolower(ltrim($query['query'])),
                'select',
            ));

        $this->assertLessThanOrEqual(5, $selectQueries->count());
    }

    public function test_completed_ai_analysis_produces_explained_priority(): void
    {
        [$manager, , $asset, $issue] = $this->makeContext();
        $service = $this->makeService($manager->organization_id, 'Water Supply', 'critical');
        $asset->criticalServices()->attach($service->id);
        IssueAiAnalysis::create([
            'issue_id' => $issue->id,
            'severity' => 'low',
            'status' => 'completed',
        ]);

        $this->actingAs($manager, 'web')
            ->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'high')
            ->assertJsonPath('data.priority.level', 'medium')
            ->assertJsonPath('data.priority.severity_used', 'low')
            ->assertJsonPath('data.priority.severity_source', 'ai')
            ->assertJsonPath('data.priority.manual_severity', null)
            ->assertJsonPath(
                'data.priority.reason',
                'Priority is medium because the issue has high impact on Water Supply and AI-assessed severity of low.',
            );
    }

    public function test_missing_or_failed_ai_does_not_invent_priority(): void
    {
        [$manager, , $asset, $issue] = $this->makeContext();
        $service = $this->makeService($manager->organization_id, 'Elevators', 'important');
        $asset->criticalServices()->attach($service->id);
        $this->actingAs($manager, 'web');
        $path = "/api/issues/{$issue->id}";

        $this->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.priority.level', null)
            ->assertJsonPath('data.priority.reason', 'Priority cannot be calculated because severity is unavailable.');

        $analysis = IssueAiAnalysis::create([
            'issue_id' => $issue->id,
            'severity' => 'high',
            'status' => 'failed',
        ]);
        $this->getJson($path)
            ->assertJsonPath('data.priority.level', null)
            ->assertJsonPath('data.priority.severity_source', null);

        $analysis->status = 'completed';
        $analysis->save();
        $this->getJson($path)
            ->assertJsonPath('data.priority.level', 'high')
            ->assertJsonPath('data.priority.severity_used', 'high')
            ->assertJsonPath('data.priority.severity_source', 'ai');
    }

    public function test_manual_severity_overrides_ai_and_clearing_restores_ai_priority(): void
    {
        [$manager, , $asset, $issue] = $this->makeContext();
        $service = $this->makeService($manager->organization_id, 'Water Supply', 'critical');
        $asset->criticalServices()->attach($service->id);
        IssueAiAnalysis::create([
            'issue_id' => $issue->id,
            'severity' => 'low',
            'status' => 'completed',
        ]);
        $this->actingAs($manager, 'web');
        $path = "/api/issues/{$issue->id}";

        $this->getJson($path)
            ->assertJsonPath('data.priority.level', 'medium')
            ->assertJsonPath('data.priority.severity_source', 'ai');

        $this->patchJson("{$path}/severity", ['manual_severity' => 'high'])
            ->assertOk();
        $this->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.priority.level', 'high')
            ->assertJsonPath('data.priority.severity_used', 'high')
            ->assertJsonPath('data.priority.severity_source', 'manual')
            ->assertJsonPath('data.priority.manual_severity', 'high')
            ->assertJsonPath(
                'data.priority.reason',
                'Priority is high because the issue has high impact on Water Supply and manually set severity of high.',
            );

        $this->patchJson("{$path}/severity", ['manual_severity' => null])
            ->assertOk();
        $this->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.priority.level', 'medium')
            ->assertJsonPath('data.priority.severity_used', 'low')
            ->assertJsonPath('data.priority.severity_source', 'ai')
            ->assertJsonPath('data.priority.manual_severity', null);
    }

    public function test_manual_severity_calculates_priority_without_ai(): void
    {
        [$manager, , $asset, $issue] = $this->makeContext();
        $service = $this->makeService($manager->organization_id, 'Elevators', 'important');
        $asset->criticalServices()->attach($service->id);
        $this->actingAs($manager, 'web');

        $this->patchJson("/api/issues/{$issue->id}/severity", ['manual_severity' => 'high'])
            ->assertOk();
        $this->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'medium')
            ->assertJsonPath('data.priority.level', 'high')
            ->assertJsonPath('data.priority.severity_used', 'high')
            ->assertJsonPath('data.priority.severity_source', 'manual');
    }

    public function test_manual_severity_does_not_create_priority_without_affected_services(): void
    {
        [$manager, , , $issue] = $this->makeContext();
        $this->actingAs($manager, 'web');

        $this->patchJson("/api/issues/{$issue->id}/severity", ['manual_severity' => 'high'])
            ->assertOk();
        $this->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'unknown')
            ->assertJsonPath('data.priority.level', null)
            ->assertJsonPath('data.priority.severity_used', 'high')
            ->assertJsonPath('data.priority.severity_source', 'manual')
            ->assertJsonPath('data.priority.reason', 'Priority cannot be calculated because the impact is unknown.');
    }

    public function test_calculator_exposes_decisive_service_only_for_valid_input(): void
    {
        $calculator = new ServiceImpactCalculator;
        $normal = new CriticalService(['name' => 'Cooling', 'criticality' => 'normal']);
        $normal->id = 10;
        $critical = new CriticalService(['name' => 'Water', 'criticality' => 'critical']);
        $critical->id = 11;

        $impact = $calculator->calculate(collect([$normal, $critical]));

        $this->assertSame('high', $impact['level']);
        $this->assertSame(11, $impact['decisive_service']['id']);
        $this->assertCount(2, $impact['affected_services']);

        $invalid = new CriticalService(['name' => 'Unclassified', 'criticality' => 'other']);
        $this->assertSame(
            'unknown',
            $calculator->calculate(collect([$critical, $invalid]))['level'],
        );
        $this->assertNull(
            $calculator->calculate(collect([$critical, $invalid]))['decisive_service'],
        );
    }

    /**
     * @return array{User, User, Asset, Issue}
     */
    private function makeContext(): array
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

        return [$manager, $reporter, $asset, $issue];
    }

    private function makeService(
        int $organizationId,
        string $name,
        string $criticality,
    ): CriticalService {
        return CriticalService::create([
            'organization_id' => $organizationId,
            'name' => $name,
            'criticality' => $criticality,
        ]);
    }
}
