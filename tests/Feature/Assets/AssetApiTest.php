<?php

namespace Tests\Feature\Assets;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_list_assets(): void
    {
        $this->getJson('/api/v1/assets')
            ->assertUnauthorized();
    }

    public function test_inactive_user_cannot_list_assets(): void
    {
        $user = $this->createUser(status: 'inactive');

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/assets')
            ->assertForbidden();
    }

    public function test_user_without_maintenance_manager_role_cannot_list_assets(): void
    {
        $user = $this->createUser(role: 'organization_admin');

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/assets')
            ->assertForbidden();
    }

    public function test_maintenance_manager_only_sees_assets_from_own_organization(): void
    {
        $firstOrganizationId = $this->createOrganization('First Organization');
        $secondOrganizationId = $this->createOrganization('Second Organization');

        $user = $this->createUser(
            organizationId: $firstOrganizationId,
        );

        $firstSiteId = $this->createSite(
            $firstOrganizationId,
            'First Site',
        );

        $secondSiteId = $this->createSite(
            $secondOrganizationId,
            'Second Site',
        );

        $this->createAsset(
            $firstOrganizationId,
            $firstSiteId,
            'FIRST-001',
        );

        $this->createAsset(
            $secondOrganizationId,
            $secondSiteId,
            'SECOND-001',
        );

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/assets')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'FIRST-001')
            ->assertJsonMissing([
                'code' => 'SECOND-001',
            ]);
    }

    public function test_maintenance_manager_can_create_asset_for_own_organization(): void
    {
        $organizationId = $this->createOrganization('Asset Organization');
        $user = $this->createUser(organizationId: $organizationId);
        $siteId = $this->createSite($organizationId, 'Main Site');

        $response = $this->actingAs($user, 'web')
            ->postJson('/api/v1/assets', [
                'name' => 'Main Generator',
                'code' => 'GEN-001',
                'type' => 'Generator',
                'site_id' => $siteId,
                'status' => 'operational',
                'description' => 'Main backup generator',
                'manufacturer' => 'Test Manufacturer',
                'model' => 'Model A',
                'serial_number' => 'SERIAL-001',
            ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.code', 'GEN-001')
            ->assertJsonPath('data.status', 'operational')
            ->assertJsonPath('data.site_id', $siteId);

        $this->assertDatabaseHas('assets', [
            'organization_id' => $organizationId,
            'site_id' => $siteId,
            'code' => 'GEN-001',
            'status' => 'operational',
        ]);
    }

    public function test_user_cannot_override_asset_organization(): void
    {
        $userOrganizationId = $this->createOrganization(
            'User Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Other Organization',
        );

        $user = $this->createUser(
            organizationId: $userOrganizationId,
        );

        $siteId = $this->createSite(
            $userOrganizationId,
            'User Site',
        );

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/assets', [
                'name' => 'Protected Asset',
                'code' => 'PROTECTED-001',
                'type' => 'Machine',
                'site_id' => $siteId,
                'status' => 'operational',
                'organization_id' => $otherOrganizationId,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('organization_id');

        $this->assertDatabaseMissing('assets', [
            'code' => 'PROTECTED-001',
        ]);
    }

    public function test_user_cannot_create_asset_for_site_from_another_organization(): void
    {
        $userOrganizationId = $this->createOrganization(
            'User Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Other Organization',
        );

        $user = $this->createUser(
            organizationId: $userOrganizationId,
        );

        $otherSiteId = $this->createSite(
            $otherOrganizationId,
            'Other Site',
        );

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/assets', [
                'name' => 'Invalid Site Asset',
                'code' => 'INVALID-SITE-001',
                'type' => 'Machine',
                'site_id' => $otherSiteId,
                'status' => 'operational',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('site_id');

        $this->assertDatabaseMissing('assets', [
            'code' => 'INVALID-SITE-001',
        ]);
    }

    public function test_asset_status_must_be_an_approved_value(): void
    {
        $organizationId = $this->createOrganization(
            'Status Organization',
        );

        $user = $this->createUser(
            organizationId: $organizationId,
        );

        $siteId = $this->createSite(
            $organizationId,
            'Status Site',
        );

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/assets', [
                'name' => 'Invalid Status Asset',
                'code' => 'INVALID-STATUS-001',
                'type' => 'Machine',
                'site_id' => $siteId,
                'status' => 'invalid_status',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseMissing('assets', [
            'code' => 'INVALID-STATUS-001',
        ]);
    }

    public function test_asset_code_is_unique_only_within_same_organization(): void
    {
        $firstOrganizationId = $this->createOrganization(
            'First Code Organization',
        );

        $secondOrganizationId = $this->createOrganization(
            'Second Code Organization',
        );

        $user = $this->createUser(
            organizationId: $firstOrganizationId,
        );

        $firstSiteId = $this->createSite(
            $firstOrganizationId,
            'First Code Site',
        );

        $secondSiteId = $this->createSite(
            $secondOrganizationId,
            'Second Code Site',
        );

        $this->createAsset(
            $secondOrganizationId,
            $secondSiteId,
            'SHARED-001',
        );

        $payload = [
            'name' => 'Shared Code Asset',
            'code' => 'SHARED-001',
            'type' => 'Machine',
            'site_id' => $firstSiteId,
            'status' => 'operational',
        ];

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/assets', $payload)
            ->assertCreated();

        $this->postJson('/api/v1/assets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseCount('assets', 2);
    }

    public function test_user_without_maintenance_manager_role_cannot_create_asset(): void
    {
        $organizationId = $this->createOrganization(
            'Unauthorized Organization',
        );

        $user = $this->createUser(
            organizationId: $organizationId,
            role: 'organization_admin',
        );

        $siteId = $this->createSite(
            $organizationId,
            'Unauthorized Site',
        );

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/assets', [
                'name' => 'Unauthorized Asset',
                'code' => 'UNAUTHORIZED-001',
                'type' => 'Machine',
                'site_id' => $siteId,
                'status' => 'operational',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('assets', [
            'code' => 'UNAUTHORIZED-001',
        ]);
    }

    public function test_user_cannot_view_or_update_asset_from_another_organization(): void
    {
        $userOrganizationId = $this->createOrganization(
            'User Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Other Organization',
        );

        $user = $this->createUser(
            organizationId: $userOrganizationId,
        );

        $otherSiteId = $this->createSite(
            $otherOrganizationId,
            'Other Site',
        );

        $otherAssetId = $this->createAsset(
            $otherOrganizationId,
            $otherSiteId,
            'OTHER-ASSET-001',
        );

        $this->actingAs($user, 'web')
            ->getJson("/api/v1/assets/{$otherAssetId}")
            ->assertNotFound();

        $this->patchJson("/api/v1/assets/{$otherAssetId}", [
            'status' => 'under_maintenance',
        ])->assertNotFound();

        $this->assertDatabaseHas('assets', [
            'id' => $otherAssetId,
            'organization_id' => $otherOrganizationId,
            'status' => 'operational',
        ]);
    }

    public function test_asset_update_rejects_foreign_tenant_and_invalid_status(): void
    {
        $userOrganizationId = $this->createOrganization(
            'Update Organization',
        );

        $otherOrganizationId = $this->createOrganization(
            'Other Update Organization',
        );

        $user = $this->createUser(
            organizationId: $userOrganizationId,
        );

        $userSiteId = $this->createSite(
            $userOrganizationId,
            'Update Site',
        );

        $otherSiteId = $this->createSite(
            $otherOrganizationId,
            'Other Update Site',
        );

        $assetId = $this->createAsset(
            $userOrganizationId,
            $userSiteId,
            'UPDATE-001',
        );

        $this->actingAs($user, 'web')
            ->patchJson("/api/v1/assets/{$assetId}", [
                'organization_id' => $otherOrganizationId,
                'site_id' => $otherSiteId,
                'status' => 'invalid_status',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'organization_id',
                'site_id',
                'status',
            ]);

        $this->assertDatabaseHas('assets', [
            'id' => $assetId,
            'organization_id' => $userOrganizationId,
            'site_id' => $userSiteId,
            'status' => 'operational',
        ]);
    }

    public function test_user_without_maintenance_manager_role_cannot_update_asset(): void
    {
        $organizationId = $this->createOrganization(
            'Unauthorized Update Organization',
        );

        $user = $this->createUser(
            organizationId: $organizationId,
            role: 'organization_admin',
        );

        $siteId = $this->createSite(
            $organizationId,
            'Unauthorized Update Site',
        );

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'UNAUTHORIZED-UPDATE-001',
        );

        $this->actingAs($user, 'web')
            ->patchJson("/api/v1/assets/{$assetId}", [
                'status' => 'under_maintenance',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('assets', [
            'id' => $assetId,
            'status' => 'operational',
        ]);
    }

    public function test_asset_update_rejects_duplicate_code_within_organization(): void
    {
        $organizationId = $this->createOrganization(
            'Duplicate Update Organization',
        );

        $user = $this->createUser(
            organizationId: $organizationId,
        );

        $siteId = $this->createSite(
            $organizationId,
            'Duplicate Update Site',
        );

        $this->createAsset(
            $organizationId,
            $siteId,
            'EXISTING-001',
        );

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'UPDATE-TARGET-001',
        );

        $this->actingAs($user, 'web')
            ->patchJson("/api/v1/assets/{$assetId}", [
                'code' => 'EXISTING-001',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertDatabaseHas('assets', [
            'id' => $assetId,
            'code' => 'UPDATE-TARGET-001',
        ]);
    }

    public function test_maintenance_manager_can_view_asset_details(): void
    {
        $organizationId = $this->createOrganization(
            'Details Organization',
        );

        $user = $this->createUser(
            organizationId: $organizationId,
        );

        $siteId = $this->createSite(
            $organizationId,
            'Details Site',
        );

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'DETAILS-001',
        );

        $serviceId = DB::table('critical_services')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'Electricity',
            'criticality' => 'critical',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);

        $this->actingAs($user, 'web')
            ->getJson("/api/v1/assets/{$assetId}")
            ->assertOk()
            ->assertJsonPath('data.id', $assetId)
            ->assertJsonPath('data.code', 'DETAILS-001')
            ->assertJsonPath('data.site.id', $siteId)
            ->assertJsonPath('data.site.name', 'Details Site')
            ->assertJsonPath(
                'data.critical_services.0.id',
                $serviceId,
            )
            ->assertJsonPath(
                'data.critical_services.0.criticality',
                'critical',
            );
    }

    public function test_maintenance_manager_can_update_asset(): void
    {
        $organizationId = $this->createOrganization(
            'Successful Update Organization',
        );

        $user = $this->createUser(
            organizationId: $organizationId,
        );

        $originalSiteId = $this->createSite(
            $organizationId,
            'Original Site',
        );

        $newSiteId = $this->createSite(
            $organizationId,
            'New Site',
        );

        $assetId = $this->createAsset(
            $organizationId,
            $originalSiteId,
            'UPDATE-SUCCESS-001',
        );

        $this->actingAs($user, 'web')
            ->patchJson("/api/v1/assets/{$assetId}", [
                'name' => 'Updated Asset',
                'code' => 'UPDATE-SUCCESS-001',
                'site_id' => $newSiteId,
                'status' => 'under_maintenance',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $assetId)
            ->assertJsonPath('data.name', 'Updated Asset')
            ->assertJsonPath('data.code', 'UPDATE-SUCCESS-001')
            ->assertJsonPath('data.site_id', $newSiteId)
            ->assertJsonPath('data.site.id', $newSiteId)
            ->assertJsonPath(
                'data.status',
                'under_maintenance',
            );

        $this->assertDatabaseHas('assets', [
            'id' => $assetId,
            'organization_id' => $organizationId,
            'site_id' => $newSiteId,
            'name' => 'Updated Asset',
            'code' => 'UPDATE-SUCCESS-001',
            'status' => 'under_maintenance',
        ]);
    }

    public function test_asset_details_can_have_no_critical_services(): void
    {
        $organizationId = $this->createOrganization(
            'Asset Without Services Organization',
        );

        $user = $this->createUser(
            organizationId: $organizationId,
        );

        $siteId = $this->createSite(
            $organizationId,
            'Asset Without Services Site',
        );

        $assetId = $this->createAsset(
            $organizationId,
            $siteId,
            'NO-SERVICES-001',
        );

        $this->actingAs($user, 'web')
            ->getJson("/api/v1/assets/{$assetId}")
            ->assertOk()
            ->assertJsonPath('data.id', $assetId)
            ->assertJsonPath('data.site.id', $siteId)
            ->assertJsonCount(
                0,
                'data.critical_services',
            );
    }

    private function createUser(
        ?int $organizationId = null,
        string $role = 'maintenance_manager',
        string $status = 'active',
    ): User {
        $organizationId ??= $this->createOrganization(
            'Test Organization',
        );

        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function createOrganization(string $name): int
    {
        return DB::table('organizations')->insertGetId([
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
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
}
