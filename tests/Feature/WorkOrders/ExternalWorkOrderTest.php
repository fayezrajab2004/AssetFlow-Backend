<?php

namespace Tests\Feature\WorkOrders;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExternalWorkOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_oversized_external_work_order_id_returns_not_found(): void
    {
        [$manager] = $this->makeContext();
        $this->actingAs($manager, 'web')
            ->patchJson('/api/work-orders/999999999999999999999999999/external', [
                'status' => 'in_progress',
            ])->assertNotFound();
    }

    public function test_manager_creates_starts_and_completes_external_work_without_a_technician(): void
    {
        [$manager, $issue] = $this->makeContext();

        $created = $this->actingAs($manager, 'web')->postJson('/api/work-orders', [
            'issue_id' => $issue->id,
            'maintenance_type' => 'external',
            'external_provider_name' => 'Repair Company',
            'external_provider_contact' => '0599000000',
            'external_reason' => 'Requires specialist repair',
        ])->assertCreated()
            ->assertJsonPath('data.maintenance_type', 'external')
            ->assertJsonPath('data.assigned_to', null)
            ->assertJsonPath('data.external_provider_name', 'Repair Company');

        $id = $created->json('data.id');
        $this->patchJson("/api/work-orders/{$id}/external", [
            'status' => 'in_progress',
            'external_service_cost' => '125.50',
        ])->assertOk()->assertJsonPath('data.status', 'in_progress');

        $this->patchJson("/api/work-orders/{$id}/external", [
            'status' => 'completed',
            'diagnosis' => 'Motor failed',
            'repair_notes' => 'Motor replaced by provider',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.external_service_cost', '125.50')
            ->assertJsonPath('data.assigned_to', null);

        $this->assertDatabaseHas('work_orders', [
            'id' => $id,
            'maintenance_type' => 'external',
            'status' => 'completed',
            'assigned_to' => null,
            'external_service_cost' => '125.5',
        ]);
        $this->assertNotNull($issue->workOrder->fresh()->started_at);
        $this->assertNotNull($issue->workOrder->fresh()->completed_at);

        $this->getJson("/api/work-orders/{$id}")
            ->assertOk()
            ->assertJsonPath('data.external_provider_name', 'Repair Company')
            ->assertJsonPath('data.total_cost', '125.50');
        $this->getJson("/api/assets/{$issue->asset_id}/maintenance-history")
            ->assertOk()
            ->assertJsonPath('data.0.maintenance_type', 'external')
            ->assertJsonPath('data.0.external_service_cost', '125.50')
            ->assertJsonPath('data.0.total_cost', '125.50')
            ->assertJsonPath('data.0.technician_id', null);
    }

    public function test_external_work_cannot_be_assigned_to_or_changed_by_a_technician(): void
    {
        [$manager, $issue] = $this->makeContext();
        $technician = $this->makeUser('technician', $manager->organization_id);
        $id = $this->createExternal($manager, $issue);

        $this->actingAs($manager, 'web')
            ->patchJson("/api/work-orders/{$id}/assign", ['technician_id' => $technician->id])
            ->assertStatus(409);

        $this->app['auth']->forgetGuards();
        $this->actingAs($technician, 'web');
        $this->getJson('/api/my-work-orders')->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/work-orders/{$id}")->assertNotFound();
        $this->patchJson("/api/work-orders/{$id}/status", ['status' => 'in_progress'])
            ->assertNotFound();
        $this->patchJson("/api/work-orders/{$id}/external", ['status' => 'in_progress'])
            ->assertForbidden();

        $this->assertDatabaseHas('work_orders', [
            'id' => $id,
            'status' => 'open',
            'assigned_to' => null,
        ]);
    }

    public function test_external_updates_are_manager_only_and_tenant_scoped(): void
    {
        [$manager, $issue] = $this->makeContext();
        $this->patchJson('/api/work-orders/999999/external', ['status' => 'in_progress'])
            ->assertUnauthorized();

        $id = $this->createExternal($manager, $issue);

        $foreignManager = $this->makeUser('maintenance_manager');
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreignManager, 'web')
            ->patchJson("/api/work-orders/{$id}/external", ['status' => 'in_progress'])
            ->assertNotFound();

        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($reporter, 'web')
            ->patchJson("/api/work-orders/{$id}/external", ['status' => 'in_progress'])
            ->assertForbidden();

        $this->assertDatabaseHas('work_orders', ['id' => $id, 'status' => 'open']);
    }

    public function test_external_transition_order_and_completed_immutability_are_enforced(): void
    {
        [$manager, $issue] = $this->makeContext();
        $id = $this->createExternal($manager, $issue);
        $this->actingAs($manager, 'web');

        $this->patchJson("/api/work-orders/{$id}/external", ['status' => 'completed'])
            ->assertStatus(409);
        $this->patchJson("/api/work-orders/{$id}/external", ['status' => 'in_progress'])
            ->assertOk();
        $this->patchJson("/api/work-orders/{$id}/external", ['status' => 'in_progress'])
            ->assertStatus(409);
        $this->patchJson("/api/work-orders/{$id}/external", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.external_service_cost', null);
        $this->patchJson("/api/work-orders/{$id}/external", ['external_service_cost' => '1.00'])
            ->assertStatus(409);
    }

    public function test_internal_orders_remain_internal_and_external_fields_are_validated(): void
    {
        [$manager, $issue] = $this->makeContext();
        $this->actingAs($manager, 'web');

        $this->postJson('/api/work-orders', [
            'issue_id' => $issue->id,
            'maintenance_type' => 'external',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['external_provider_name', 'external_reason']);

        $this->postJson('/api/work-orders', [
            'issue_id' => $issue->id,
            'maintenance_type' => 'external',
            'external_provider_name' => 'Repair Company',
            'external_reason' => 'Specialist repair',
            'external_service_cost' => '-1.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('external_service_cost');

        $created = $this->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertCreated()
            ->assertJsonPath('data.maintenance_type', 'internal');
        $this->patchJson("/api/work-orders/{$created->json('data.id')}/external", [
            'status' => 'in_progress',
        ])->assertStatus(409);
    }

    private function createExternal(User $manager, Issue $issue): int
    {
        return $this->actingAs($manager, 'web')->postJson('/api/work-orders', [
            'issue_id' => $issue->id,
            'maintenance_type' => 'external',
            'external_provider_name' => 'Repair Company',
            'external_reason' => 'Specialist repair',
        ])->assertCreated()->json('data.id');
    }

    private function makeContext(): array
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $site = Site::create([
            'organization_id' => $manager->organization_id,
            'name' => 'Site '.uniqid(),
        ]);
        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Asset '.uniqid(),
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $manager->organization_id;
        $asset->save();

        return [$manager, Issue::factory()->forReporter($reporter, $asset)->create()];
    }

    private function makeUser(string $role, ?int $organizationId = null): User
    {
        if ($organizationId === null) {
            $organization = new Organization;
            $organization->name = 'Organization '.uniqid();
            $organization->save();
            $organizationId = $organization->id;
        }

        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => 'active',
        ]);
    }
}
