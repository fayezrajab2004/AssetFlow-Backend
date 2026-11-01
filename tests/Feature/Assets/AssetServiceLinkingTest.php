<?php

namespace Tests\Feature\Assets;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetServiceLinkingTest extends TestCase
{
    use RefreshDatabase;

    public function test_maintenance_manager_can_link_service_to_asset(): void
    {
        $organizationId = $this->createOrganization('Link Organization');
        $user = $this->createUser($organizationId);
        $siteId = $this->createSite($organizationId, 'Link Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'LINK-001',
        );

        $serviceId = $this->createService(
            $organizationId,
            'Emergency Power',
        );

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$assetId}/services", [
                'service_id' => $serviceId,
            ])
            ->assertCreated()
            ->assertJsonPath('data.id', $assetId)
            ->assertJsonPath(
                'data.critical_services.0.id',
                $serviceId,
            )
            ->assertJsonPath(
                'data.critical_services.0.name',
                'Emergency Power',
            );

        $this->assertDatabaseHas('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);
    }

    public function test_duplicate_link_is_rejected_with_conflict(): void
    {
        $organizationId = $this->createOrganization(
            'Duplicate Link Organization',
        );

        $user = $this->createUser($organizationId);
        $siteId = $this->createSite($organizationId, 'Duplicate Link Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'DUPLICATE-LINK-001',
        );

        $serviceId = $this->createService(
            $organizationId,
            'Duplicate Service',
        );

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$assetId}/services", [
                'service_id' => $serviceId,
            ])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'This service is already linked to the asset.',
            ]);

        $this->assertDatabaseCount('asset_service', 1);
    }

    public function test_user_cannot_link_service_from_another_organization(): void
    {
        $userOrganizationId = $this->createOrganization(
            'User Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Other Service Organization',
        );

        $user = $this->createUser($userOrganizationId);
        $siteId = $this->createSite($userOrganizationId, 'User Site');

        $assetId = $this->createAsset(
            $userOrganizationId,
            $siteId,
            'USER-ASSET-001',
        );

        $otherServiceId = $this->createService(
            $otherOrganizationId,
            'Foreign Service',
        );

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$assetId}/services", [
                'service_id' => $otherServiceId,
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $otherServiceId,
        ]);
    }

    public function test_user_cannot_link_asset_from_another_organization(): void
    {
        $userOrganizationId = $this->createOrganization(
            'User Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Other Asset Organization',
        );

        $user = $this->createUser($userOrganizationId);

        $otherSiteId = $this->createSite(
            $otherOrganizationId,
            'Other Asset Site',
        );

        $otherAssetId = $this->createAsset(
            $otherOrganizationId,
            $otherSiteId,
            'FOREIGN-ASSET-001',
        );

        $userServiceId = $this->createService(
            $userOrganizationId,
            'User Service',
        );

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$otherAssetId}/services", [
                'service_id' => $userServiceId,
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('asset_service', [
            'asset_id' => $otherAssetId,
            'service_id' => $userServiceId,
        ]);
    }

    public function test_maintenance_manager_can_unlink_service_without_deleting_records(): void
    {
        $organizationId = $this->createOrganization(
            'Unlink Organization',
        );

        $user = $this->createUser($organizationId);
        $siteId = $this->createSite($organizationId, 'Unlink Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'UNLINK-001',
        );

        $serviceId = $this->createService(
            $organizationId,
            'Unlink Service',
        );

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);

        $this->actingAs($user, 'web')
            ->deleteJson(
                "/api/assets/{$assetId}/services/{$serviceId}",
            )
            ->assertNoContent();

        $this->assertDatabaseMissing('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);

        $this->assertDatabaseHas('assets', [
            'id' => $assetId,
        ]);

        $this->assertDatabaseHas('critical_services', [
            'id' => $serviceId,
        ]);
    }

    public function test_user_cannot_unlink_service_from_another_organization(): void
    {
        $userOrganizationId = $this->createOrganization(
            'Unlink User Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Unlink Other Organization',
        );

        $user = $this->createUser($userOrganizationId);
        $siteId = $this->createSite($userOrganizationId, 'Unlink User Site');

        $assetId = $this->createAsset(
            $userOrganizationId,
            $siteId,
            'UNLINK-TENANT-001',
        );

        $otherServiceId = $this->createService(
            $otherOrganizationId,
            'Foreign Unlink Service',
        );

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $otherServiceId,
        ]);

        $this->actingAs($user, 'web')
            ->deleteJson(
                "/api/assets/{$assetId}/services/{$otherServiceId}",
            )
            ->assertNotFound();

        $this->assertDatabaseHas('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $otherServiceId,
        ]);
    }

    public function test_guest_cannot_link_or_unlink_services(): void
    {
        $organizationId = $this->createOrganization(
            'Guest Organization',
        );

        $siteId = $this->createSite($organizationId, 'Guest Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'GUEST-LINK-001',
        );

        $serviceId = $this->createService(
            $organizationId,
            'Guest Service',
        );

        $this->postJson("/api/assets/{$assetId}/services", [
            'service_id' => $serviceId,
        ])->assertUnauthorized();

        $this->deleteJson(
            "/api/assets/{$assetId}/services/{$serviceId}",
        )->assertUnauthorized();
    }

    public function test_inactive_user_cannot_link_or_unlink_services(): void
    {
        $organizationId = $this->createOrganization(
            'Inactive Organization',
        );

        $user = $this->createUser(
            $organizationId,
            status: 'inactive',
        );

        $siteId = $this->createSite($organizationId, 'Inactive Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'INACTIVE-LINK-001',
        );

        $serviceId = $this->createService(
            $organizationId,
            'Inactive Service',
        );

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$assetId}/services", [
                'service_id' => $serviceId,
            ])
            ->assertForbidden();

        $this->deleteJson(
            "/api/assets/{$assetId}/services/{$serviceId}",
        )->assertForbidden();
    }

    public function test_technician_cannot_link_or_unlink_services(): void
    {
        $organizationId = $this->createOrganization(
            'Technician Organization',
        );

        $user = $this->createUser(
            $organizationId,
            role: 'technician',
        );

        $siteId = $this->createSite($organizationId, 'Technician Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'TECHNICIAN-LINK-001',
        );

        $serviceId = $this->createService(
            $organizationId,
            'Technician Service',
        );

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$assetId}/services", [
                'service_id' => $serviceId,
            ])
            ->assertForbidden();

        $this->deleteJson(
            "/api/assets/{$assetId}/services/{$serviceId}",
        )->assertForbidden();
    }

    public function test_reporter_cannot_link_or_unlink_services(): void
    {
        $organizationId = $this->createOrganization('Reporter Linking Organization');
        $reporter = $this->createUser($organizationId, role: 'reporter');
        $siteId = $this->createSite($organizationId, 'Reporter Site');
        $assetId = $this->createAsset($organizationId, $siteId, 'REPORTER-LINK-001');
        $serviceId = $this->createService($organizationId, 'Reporter Service');

        $this->actingAs($reporter, 'web')
            ->postJson("/api/assets/{$assetId}/services", [
                'service_id' => $serviceId,
            ])
            ->assertForbidden();

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);

        $this->deleteJson("/api/assets/{$assetId}/services/{$serviceId}")
            ->assertForbidden();

        $this->assertDatabaseHas('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);
    }

    public function test_service_id_is_required_when_linking(): void
    {
        $organizationId = $this->createOrganization(
            'Validation Organization',
        );

        $user = $this->createUser($organizationId);
        $siteId = $this->createSite($organizationId, 'Validation Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'VALIDATION-LINK-001',
        );

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$assetId}/services", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('service_id');
    }

    public function test_user_cannot_unlink_asset_from_another_organization(): void
    {
        $userOrganizationId = $this->createOrganization(
            'Unlink User Asset Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Unlink Foreign Asset Organization',
        );

        $user = $this->createUser($userOrganizationId);

        $otherSiteId = $this->createSite(
            $otherOrganizationId,
            'Unlink Foreign Asset Site',
        );

        $otherAssetId = $this->createAsset(
            $otherOrganizationId,
            $otherSiteId,
            'UNLINK-FOREIGN-ASSET-001',
        );

        $otherServiceId = $this->createService(
            $otherOrganizationId,
            'Unlink Foreign Asset Service',
        );

        DB::table('asset_service')->insert([
            'asset_id' => $otherAssetId,
            'service_id' => $otherServiceId,
        ]);

        $this->actingAs($user, 'web')
            ->deleteJson(
                "/api/assets/{$otherAssetId}/services/{$otherServiceId}",
            )
            ->assertNotFound();

        $this->assertDatabaseHas('asset_service', [
            'asset_id' => $otherAssetId,
            'service_id' => $otherServiceId,
        ]);
    }

    public function test_missing_service_returns_not_found(): void
    {
        $organizationId = $this->createOrganization(
            'Missing Service Organization',
        );

        $user = $this->createUser($organizationId);
        $siteId = $this->createSite($organizationId, 'Missing Service Site');

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'MISSING-SERVICE-001',
        );

        $missingServiceId = 999999;

        $this->actingAs($user, 'web')
            ->postJson("/api/assets/{$assetId}/services", [
                'service_id' => $missingServiceId,
            ])
            ->assertNotFound();

        $this->deleteJson(
            "/api/assets/{$assetId}/services/{$missingServiceId}",
        )->assertNotFound();
    }

    private function createOrganization(string $name): int
    {
        return DB::table('organizations')->insertGetId([
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createUser(
        int $organizationId,
        string $role = 'maintenance_manager',
        string $status = 'active',
    ): User {
        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function createSite(
        int $organizationId,
        string $name,
    ): int {
        return DB::table('sites')->insertGetId([
            'organization_id' => $organizationId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createAsset(
        int $organizationId,
        int $siteId,
        string $code,
    ): int {
        return DB::table('assets')->insertGetId([
            'organization_id' => $organizationId,
            'site_id' => $siteId,
            'name' => 'Test Asset',
            'code' => $code,
            'type' => 'Machine',
            'status' => 'operational',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createService(
        int $organizationId,
        string $name,
    ): int {
        return DB::table('critical_services')->insertGetId([
            'organization_id' => $organizationId,
            'name' => $name,
            'criticality' => 'critical',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
