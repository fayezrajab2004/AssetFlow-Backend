<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SprintOneIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_session_login_allows_me_and_logout_ends_access(): void
    {
        $organizationId = $this->createOrganization('Session Organization');
        $manager = $this->createUser($organizationId);

        $this->withHeader('Origin', 'http://localhost:5173');

        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        $this->postJson('/login', [
            'email' => $manager->email,
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('user.id', $manager->id);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $manager->id)
            ->assertJsonPath('organization_id', $organizationId);

        $this->postJson('/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Logged out successfully');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_manager_can_complete_sprint_one_workflow_through_http(): void
    {
        $organizationId = $this->createOrganization('Workflow Organization');
        $manager = $this->createUser($organizationId);
        $this->actingAs($manager, 'web');

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $manager->id)
            ->assertJsonPath('role', 'maintenance_manager')
            ->assertJsonPath('organization_id', $organizationId);

        $userId = $this->postJson('/api/users', [
            'name' => 'Workflow Technician',
            'email' => 'workflow-technician@example.test',
            'role' => 'technician',
            'password' => 'local-test-password',
        ])->assertCreated()
            ->assertJsonPath('data.organization_id', $organizationId)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonMissingPath('data.password')
            ->json('data.id');

        $siteId = $this->postJson('/api/sites', [
            'name' => 'Workflow Site',
            'location' => 'Building A',
        ])->assertCreated()
            ->assertJsonPath('data.organization_id', $organizationId)
            ->json('data.id');

        $assetId = $this->postJson('/api/assets', [
            'name' => 'Backup Generator',
            'code' => 'WORKFLOW-GEN-001',
            'type' => 'Generator',
            'site_id' => $siteId,
            'status' => 'operational',
        ])->assertCreated()
            ->assertJsonPath('data.site_id', $siteId)
            ->json('data.id');

        $serviceId = $this->postJson('/api/services', [
            'name' => 'Emergency Power',
            'criticality' => 'critical',
        ])->assertCreated()
            ->assertJsonPath('data.organization_id', $organizationId)
            ->json('data.id');

        $this->postJson("/api/assets/{$assetId}/services", [
            'service_id' => $serviceId,
        ])->assertCreated()
            ->assertJsonPath('data.id', $assetId)
            ->assertJsonPath('data.critical_services.0.id', $serviceId);

        $this->getJson("/api/assets/{$assetId}")
            ->assertOk()
            ->assertJsonPath('data.site.id', $siteId)
            ->assertJsonPath('data.critical_services.0.id', $serviceId)
            ->assertJsonPath('data.critical_services.0.criticality', 'critical');

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'organization_id' => $organizationId,
        ]);
        $this->assertDatabaseHas('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);
    }

    public function test_manager_cannot_read_foreign_entities_or_link_across_organizations(): void
    {
        $ownOrganizationId = $this->createOrganization('Own Organization');
        $foreignOrganizationId = $this->createOrganization('Foreign Organization');
        $ownManager = $this->createUser($ownOrganizationId);
        $foreignManager = $this->createUser($foreignOrganizationId);

        $this->actingAs($foreignManager, 'web');
        $foreignUserId = $this->postJson('/api/users', [
            'name' => 'Foreign Reporter',
            'email' => 'foreign-reporter@example.test',
            'role' => 'reporter',
            'password' => 'local-test-password',
        ])->assertCreated()->json('data.id');
        $foreignSiteId = $this->postJson('/api/sites', [
            'name' => 'Foreign Site',
        ])->assertCreated()->json('data.id');
        $foreignAssetId = $this->postJson('/api/assets', [
            'name' => 'Foreign Generator',
            'code' => 'FOREIGN-GEN-001',
            'type' => 'Generator',
            'site_id' => $foreignSiteId,
            'status' => 'operational',
        ])->assertCreated()->json('data.id');
        $foreignServiceId = $this->postJson('/api/services', [
            'name' => 'Foreign Power',
            'criticality' => 'important',
        ])->assertCreated()->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->actingAs($ownManager, 'web');
        $ownSiteId = $this->postJson('/api/sites', [
            'name' => 'Own Site',
        ])->assertCreated()->json('data.id');
        $ownAssetId = $this->postJson('/api/assets', [
            'name' => 'Own Generator',
            'code' => 'OWN-GEN-001',
            'type' => 'Generator',
            'site_id' => $ownSiteId,
            'status' => 'operational',
        ])->assertCreated()->json('data.id');
        $ownServiceId = $this->postJson('/api/services', [
            'name' => 'Own Power',
            'criticality' => 'normal',
        ])->assertCreated()->json('data.id');

        $this->getJson("/api/users/{$foreignUserId}")->assertNotFound();
        $this->getJson("/api/sites/{$foreignSiteId}")->assertNotFound();
        $this->getJson("/api/assets/{$foreignAssetId}")->assertNotFound();
        $this->getJson("/api/services/{$foreignServiceId}")->assertNotFound();

        $this->postJson('/api/assets', [
            'name' => 'Invalid Site Assignment',
            'code' => 'INVALID-SITE-001',
            'type' => 'Generator',
            'site_id' => $foreignSiteId,
            'status' => 'operational',
        ])->assertUnprocessable()->assertJsonValidationErrors('site_id');

        $this->postJson("/api/assets/{$ownAssetId}/services", [
            'service_id' => $foreignServiceId,
        ])->assertNotFound();
        $this->postJson("/api/assets/{$foreignAssetId}/services", [
            'service_id' => $ownServiceId,
        ])->assertNotFound();
        $this->deleteJson("/api/assets/{$ownAssetId}/services/{$foreignServiceId}")
            ->assertNotFound();

        $this->getJson('/api/users')->assertOk()
            ->assertJsonMissing(['id' => $foreignUserId]);
        $this->getJson('/api/sites')->assertOk()
            ->assertJsonMissing(['id' => $foreignSiteId]);
        $this->getJson('/api/assets')->assertOk()
            ->assertJsonMissing(['id' => $foreignAssetId]);
        $this->getJson('/api/services')->assertOk()
            ->assertJsonMissing(['id' => $foreignServiceId]);

        $this->assertDatabaseMissing('asset_service', [
            'asset_id' => $ownAssetId,
            'service_id' => $foreignServiceId,
        ]);
    }

    public function test_technician_can_read_sites_and_services_but_cannot_write_workflow_entities(): void
    {
        $organizationId = $this->createOrganization('Role Boundary Organization');
        $manager = $this->createUser($organizationId);
        $this->actingAs($manager, 'web');

        $technicianId = $this->postJson('/api/users', [
            'name' => 'Role Boundary Technician',
            'email' => 'role-technician@example.test',
            'role' => 'technician',
            'password' => 'local-test-password',
        ])->assertCreated()->json('data.id');
        $siteId = $this->postJson('/api/sites', [
            'name' => 'Role Boundary Site',
        ])->assertCreated()->json('data.id');
        $assetId = $this->postJson('/api/assets', [
            'name' => 'Role Boundary Asset',
            'code' => 'ROLE-ASSET-001',
            'type' => 'Machine',
            'site_id' => $siteId,
            'status' => 'operational',
        ])->assertCreated()->json('data.id');
        $serviceId = $this->postJson('/api/services', [
            'name' => 'Role Boundary Service',
            'criticality' => 'normal',
        ])->assertCreated()->json('data.id');

        $technician = User::findOrFail($technicianId);
        $this->app['auth']->forgetGuards();
        $this->actingAs($technician, 'web');
        $this->getJson('/api/me')->assertOk()
            ->assertJsonPath('role', 'technician');
        $this->getJson("/api/sites/{$siteId}")->assertOk()
            ->assertJsonPath('data.id', $siteId);
        $this->getJson("/api/services/{$serviceId}")->assertOk()
            ->assertJsonPath('data.id', $serviceId);

        $this->postJson('/api/users', [
            'name' => 'Blocked User',
            'email' => 'blocked@example.test',
            'role' => 'reporter',
            'password' => 'local-test-password',
        ])->assertForbidden();
        $this->postJson('/api/sites', ['name' => 'Blocked Site'])
            ->assertForbidden();
        $this->postJson('/api/assets', [
            'name' => 'Blocked Asset',
            'code' => 'BLOCKED-001',
            'type' => 'Machine',
            'site_id' => $siteId,
            'status' => 'operational',
        ])->assertForbidden();
        $this->postJson('/api/services', [
            'name' => 'Blocked Service',
            'criticality' => 'critical',
        ])->assertForbidden();
        $this->postJson("/api/assets/{$assetId}/services", [
            'service_id' => $serviceId,
        ])->assertForbidden();
        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/assets')->assertForbidden();

        $this->assertDatabaseMissing('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);
    }

    private function createOrganization(string $name): int
    {
        return DB::table('organizations')->insertGetId(['name' => $name]);
    }

    private function createUser(int $organizationId): User
    {
        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
    }
}
