<?php

namespace Tests\Feature\WorkOrders;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateWorkOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_creates_an_open_work_order_for_an_issue_in_the_same_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $response = $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $manager->organization_id)
            ->assertJsonPath('data.issue_id', $issue->id)
            ->assertJsonPath('data.created_by', $manager->id)
            ->assertJsonPath('data.assigned_to', null)
            ->assertJsonPath('data.status', 'open');

        $this->assertDatabaseHas('work_orders', [
            'id' => $response->json('data.id'),
            'organization_id' => $manager->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => null,
            'status' => 'open',
        ]);
        $this->assertDatabaseCount('work_orders', 1);
    }

    public function test_guest_cannot_create_a_work_order(): void
    {
        $issue = $this->makeIssue($this->makeOrganization()->id);

        $this->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertUnauthorized();

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_technician_cannot_create_a_work_order(): void
    {
        $technician = $this->makeUser('technician');
        $issue = $this->makeIssue($technician->organization_id);

        $this->actingAs($technician, 'web')
            ->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertForbidden();

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_reporter_cannot_create_a_work_order(): void
    {
        $reporter = $this->makeUser('reporter');
        $issue = $this->makeIssue($reporter->organization_id, $reporter);

        $this->actingAs($reporter, 'web')
            ->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertForbidden();

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_manager_cannot_create_a_work_order_for_another_organizations_issue(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $foreignIssue = $this->makeIssue($this->makeOrganization()->id);

        $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', ['issue_id' => $foreignIssue->id])
            ->assertNotFound();

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_nonexistent_issue_returns_not_found(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', ['issue_id' => 999999])
            ->assertNotFound();

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_missing_issue_id_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('issue_id');

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_non_integer_issue_id_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', ['issue_id' => 'not-an-integer'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('issue_id');

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_second_work_order_for_the_same_issue_returns_conflict_without_creating_a_duplicate(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);

        $first = $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertCreated();

        $second = $this->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertStatus(409);

        $this->assertStringContainsString('work order already exists', strtolower($second->json('message')));
        $this->assertStringContainsString('issue', strtolower($second->json('message')));
        $this->assertDatabaseHas('work_orders', [
            'id' => $first->json('data.id'),
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
        ]);
        $this->assertDatabaseCount('work_orders', 1);
    }

    public function test_client_supplied_server_controlled_fields_are_ignored(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $issue = $this->makeIssue($manager->organization_id);
        $otherOrganization = $this->makeOrganization();
        $otherManager = $this->makeUser('maintenance_manager', $otherOrganization->id);
        $technician = $this->makeUser('technician', $otherOrganization->id);

        $response = $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', [
                'issue_id' => $issue->id,
                'organization_id' => $otherOrganization->id,
                'created_by' => $otherManager->id,
                'assigned_to' => $technician->id,
                'status' => 'completed',
                'diagnosis' => 'Client supplied diagnosis',
                'repair_notes' => 'Client supplied repair notes',
                'started_at' => '2026-11-07 09:00:00',
                'completed_at' => '2026-11-07 10:00:00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $manager->organization_id)
            ->assertJsonPath('data.issue_id', $issue->id)
            ->assertJsonPath('data.created_by', $manager->id)
            ->assertJsonPath('data.assigned_to', null)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.diagnosis', null)
            ->assertJsonPath('data.repair_notes', null)
            ->assertJsonPath('data.started_at', null)
            ->assertJsonPath('data.completed_at', null);

        $this->assertDatabaseHas('work_orders', [
            'id' => $response->json('data.id'),
            'organization_id' => $manager->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => null,
            'status' => 'open',
            'diagnosis' => null,
            'repair_notes' => null,
            'started_at' => null,
            'completed_at' => null,
        ]);
        $this->assertDatabaseCount('work_orders', 1);
    }

    private function makeOrganization(): Organization
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        return $organization;
    }

    private function makeUser(string $role, ?int $organizationId = null): User
    {
        return User::factory()->create([
            'organization_id' => $organizationId ?? $this->makeOrganization()->id,
            'role' => $role,
            'status' => 'active',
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
