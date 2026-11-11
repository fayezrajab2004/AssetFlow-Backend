<?php

namespace Tests\Feature\WorkOrders;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignTechnicianTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_assigns_an_active_technician_from_the_same_organization_to_an_open_work_order(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $technician = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager);

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $technician->id])
            ->assertOk()
            ->assertJsonPath('data.assigned_to', $technician->id);

        $this->assertDatabaseHas('work_orders', ['id' => $workOrder->id, 'assigned_to' => $technician->id]);
        $this->assertDatabaseCount('work_orders', 1);
    }

    public function test_manager_reassigns_an_open_work_order_to_another_valid_technician(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $first = $this->makeUser('technician', $manager->organization_id);
        $second = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager, ['assigned_to' => $first->id]);

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.assigned_to', $second->id);

        $this->assertDatabaseHas('work_orders', ['id' => $workOrder->id, 'assigned_to' => $second->id]);
        $this->assertDatabaseCount('work_orders', 1);
    }

    public function test_guest_cannot_assign_a_technician(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $technician = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $technician->id])
            ->assertUnauthorized();

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_technician_cannot_assign_a_technician(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $technician = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($technician, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $technician->id])
            ->assertForbidden();

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_reporter_cannot_assign_a_technician(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $technician = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($reporter, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $technician->id])
            ->assertForbidden();

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_manager_cannot_assign_a_work_order_from_another_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $foreignManager = $this->makeUser('maintenance_manager');
        $technician = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($foreignManager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $technician->id])
            ->assertNotFound();

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_nonexistent_work_order_returns_not_found(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $technician = $this->makeUser('technician', $manager->organization_id);

        $this->actingAs($manager, 'web')
            ->patchJson('/api/work-orders/999999/assign', ['technician_id' => $technician->id])
            ->assertNotFound();

        $this->assertDatabaseCount('work_orders', 0);
    }

    public function test_missing_technician_id_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_id');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_non_integer_technician_id_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_id');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_nonexistent_technician_id_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_id');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_technician_from_another_organization_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $foreignTechnician = $this->makeUser('technician');
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $foreignTechnician->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_id');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_inactive_technician_is_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $technician = $this->makeUser('technician', $manager->organization_id, 'inactive');
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $technician->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_id');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_manager_cannot_be_assigned_as_a_technician(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $manager->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_id');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_reporter_cannot_be_assigned_as_a_technician(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $reporter->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('technician_id');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
    }

    public function test_in_progress_work_order_cannot_be_assigned(): void
    {
        $this->assertAssignmentConflictsForStatus('in_progress');
    }

    public function test_completed_work_order_cannot_be_assigned(): void
    {
        $this->assertAssignmentConflictsForStatus('completed');
    }

    public function test_successful_assignment_preserves_all_other_work_order_fields(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $technician = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager, [
            'diagnosis' => 'Existing diagnosis',
            'repair_notes' => 'Existing notes',
            'started_at' => '2026-11-07 09:00:00',
            'completed_at' => '2026-11-07 10:00:00',
        ]);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", [
                'technician_id' => $technician->id,
                'status' => 'completed',
                'diagnosis' => 'Injected diagnosis',
                'repair_notes' => 'Injected notes',
                'started_at' => '2026-11-08 09:00:00',
                'completed_at' => '2026-11-08 10:00:00',
            ])
            ->assertOk()
            ->assertJsonPath('data.assigned_to', $technician->id)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.diagnosis', 'Existing diagnosis')
            ->assertJsonPath('data.repair_notes', 'Existing notes');

        $after = $workOrder->fresh()->getRawOriginal();
        $this->assertSame($technician->id, $after['assigned_to']);
        foreach (['status', 'diagnosis', 'repair_notes', 'started_at', 'completed_at'] as $field) {
            $this->assertSame($before[$field], $after[$field]);
        }
        $this->assertDatabaseCount('work_orders', 1);
    }

    private function assertAssignmentConflictsForStatus(string $status): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $assigned = $this->makeUser('technician', $manager->organization_id);
        $replacement = $this->makeUser('technician', $manager->organization_id);
        $workOrder = $this->makeWorkOrder($manager, [
            'assigned_to' => $assigned->id,
            'status' => $status,
            'diagnosis' => 'Existing diagnosis',
            'repair_notes' => 'Existing notes',
            'started_at' => '2026-11-07 09:00:00',
        ]);
        $before = $workOrder->fresh()->getRawOriginal();

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$workOrder->id}/assign", ['technician_id' => $replacement->id])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Technician assignment is only allowed for open work orders.');

        $this->assertSame($before, $workOrder->fresh()->getRawOriginal());
        $this->assertDatabaseCount('work_orders', 1);
    }

    private function makeOrganization(): Organization
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        return $organization;
    }

    private function makeUser(string $role, ?int $organizationId = null, string $status = 'active'): User
    {
        return User::factory()->create([
            'organization_id' => $organizationId ?? $this->makeOrganization()->id,
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function makeWorkOrder(User $manager, array $attributes = []): WorkOrder
    {
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $site = Site::create(['organization_id' => $manager->organization_id, 'name' => 'Test Site']);
        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Test Asset',
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $manager->organization_id;
        $asset->save();
        $issue = Issue::factory()->forReporter($reporter, $asset)->create();

        return WorkOrder::create(array_merge([
            'organization_id' => $manager->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
        ], $attributes));
    }
}
