<?php

namespace Tests\Feature\Issues;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IssueSeverityEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_set_manual_severity(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [
                'manual_severity' => 'high',
            ])
            ->assertOk()
            ->assertJsonPath('data.issue_id', $issue->id)
            ->assertJsonPath('data.manual_severity', 'high');

        $this->assertDatabaseHas('issues', [
            'id' => $issue->id,
            'manual_severity' => 'high',
        ]);
    }

    public function test_manager_can_clear_manual_severity(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $issue->manual_severity = 'high';
        $issue->save();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [
                'manual_severity' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.manual_severity', null);

        $this->assertDatabaseHas('issues', [
            'id' => $issue->id,
            'manual_severity' => null,
        ]);
    }

    public function test_invalid_severity_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [
                'manual_severity' => 'critical',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('manual_severity');
    }

    public function test_missing_severity_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('manual_severity');
    }

    public function test_reporter_cannot_update_severity(): void
    {
        $reporter = $this->makeUser('reporter');
        $issue = $this->makeIssue($reporter->organization_id, $reporter);

        $this->actingAs($reporter, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [
                'manual_severity' => 'high',
            ])
            ->assertForbidden();
    }

    public function test_technician_cannot_update_severity(): void
    {
        $technician = $this->makeUser('technician');
        $issue = $this->makeIssue($technician->organization_id);

        $this->actingAs($technician, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [
                'manual_severity' => 'high',
            ])
            ->assertForbidden();
    }

    public function test_guest_cannot_update_severity(): void
    {
        $issue = $this->makeIssue($this->makeOrganization()->id);

        $this->patchJson("/api/issues/{$issue->id}/severity", [
            'manual_severity' => 'high',
        ])->assertUnauthorized();
    }

    public function test_manager_cannot_update_issue_in_another_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $foreignReporter = $this->makeUser('reporter');
        $issue = $this->makeIssue(
            $foreignReporter->organization_id,
            $foreignReporter
        );

        $this->actingAs($manager, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [
                'manual_severity' => 'high',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('issues', [
            'id' => $issue->id,
            'manual_severity' => null,
        ]);
    }

    public function test_nonexistent_issue_returns_not_found(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->patchJson('/api/issues/'.($issue->id + 1).'/severity', [
                'manual_severity' => 'high',
            ])
            ->assertNotFound();
    }

    public function test_inactive_manager_cannot_update_severity(): void
    {
        $manager = $this->makeUser(
            'maintenance_manager',
            null,
            'inactive'
        );
        $issue = $this->makeIssue($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->patchJson("/api/issues/{$issue->id}/severity", [
                'manual_severity' => 'high',
            ])
            ->assertForbidden();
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

    private function makeIssue(
        int $organizationId,
        ?User $reporter = null
    ): Issue {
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
