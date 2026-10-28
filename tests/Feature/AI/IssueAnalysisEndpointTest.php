<?php

namespace Tests\Feature\AI;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IssueAnalysisEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_active_manager_can_analyze_issue_in_own_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);
        $analysis = [
            'category' => 'mechanical',
            'severity' => 'medium',
            'possible_causes' => ['Worn bearing'],
            'suggested_checks' => ['Inspect bearing after shutdown'],
        ];
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode($analysis, JSON_THROW_ON_ERROR)]]]],
                ],
            ]),
        ]);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertOk()
            ->assertJsonPath('data.issue_id', $issue->id)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('message', 'Issue analyzed successfully.');

        Http::assertSentCount(1);
    }

    public function test_manager_cannot_analyze_issue_in_another_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $foreignReporter = $this->makeUser('reporter');
        $issue = $this->makeIssue($foreignReporter->organization_id, $foreignReporter);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertNotFound();
    }

    public function test_reporter_cannot_request_analysis(): void
    {
        $reporter = $this->makeUser('reporter');
        $issue = $this->makeIssue($reporter->organization_id, $reporter);

        $this->actingAs($reporter, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertForbidden();
    }

    public function test_technician_cannot_request_analysis(): void
    {
        $technician = $this->makeUser('technician');
        $issue = $this->makeIssue($technician->organization_id);

        $this->actingAs($technician, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertForbidden();
    }

    public function test_guest_cannot_request_analysis(): void
    {
        $issue = $this->makeIssue($this->makeOrganization()->id);

        $this->postJson("/api/issues/{$issue->id}/analyze")
            ->assertUnauthorized();
    }

    public function test_nonexistent_issue_returns_not_found_for_manager(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->postJson('/api/issues/'.($issue->id + 1).'/analyze')
            ->assertNotFound();
    }

    public function test_inactive_manager_is_rejected_by_active_middleware(): void
    {
        $manager = $this->makeUser('maintenance_manager', null, 'inactive');
        $issue = $this->makeIssue($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->postJson("/api/issues/{$issue->id}/analyze")
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive or unauthorized.');
    }

    private function makeOrganization(): Organization
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        return $organization;
    }

    private function makeUser(
        string $role,
        ?int $organizationId = null,
        string $status = 'active',
    ): User {
        return User::factory()->create([
            'organization_id' => $organizationId ?? $this->makeOrganization()->id,
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function makeIssue(int $organizationId, ?User $reporter = null): Issue
    {
        $reporter ??= $this->makeUser('reporter', $organizationId);

        $site = Site::create([
            'organization_id' => $organizationId,
            'name' => 'Site '.uniqid(),
        ]);

        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Asset '.uniqid(),
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $organizationId;
        $asset->save();

        return Issue::factory()->forReporter($reporter, $asset)->create();
    }
}
