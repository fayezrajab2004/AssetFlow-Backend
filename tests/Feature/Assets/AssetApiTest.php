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
        $this->getJson('/api/assets')
            ->assertUnauthorized();
    }

    public function test_inactive_user_cannot_list_assets(): void
    {
        $user = $this->createUser(status: 'inactive');

        $this->actingAs($user, 'web')
            ->getJson('/api/assets')
            ->assertForbidden();
    }

    public function test_unsupported_role_cannot_list_assets(): void
    {
        $user = $this->createUser(role: 'organization_admin');

        $this->actingAs($user, 'web')
            ->getJson('/api/assets')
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
            ->getJson('/api/assets')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'FIRST-001')
            ->assertJsonMissing([
                'code' => 'SECOND-001',
            ]);
    }

    public function test_reporter_can_list_only_assets_from_own_organization(): void
    {
        $ownOrganizationId = $this->createOrganization('Reporter Organization');
        $foreignOrganizationId = $this->createOrganization('Foreign Organization');
        $reporter = $this->createUser($ownOrganizationId, 'reporter');

        $ownAssetId = $this->createAsset(
            $ownOrganizationId,
            $this->createSite($ownOrganizationId, 'Own Site'),
            'REPORTER-001',
        );
        DB::table('assets')->where('id', $ownAssetId)
            ->update(['serial_number' => 'PRIVATE-SERIAL']);
        $foreignAssetId = $this->createAsset(
            $foreignOrganizationId,
            $this->createSite($foreignOrganizationId, 'Foreign Site'),
            'FOREIGN-001',
        );

        $this->actingAs($reporter, 'web')
            ->getJson('/api/assets')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownAssetId)
            ->assertJsonMissingPath('data.0.serial_number')
            ->assertJsonMissing(['id' => $foreignAssetId]);
    }

    public function test_reporter_can_view_own_asset_but_not_foreign_asset_or_service(): void
    {
        $ownOrganizationId = $this->createOrganization('Reporter Details Organization');
        $foreignOrganizationId = $this->createOrganization('Foreign Details Organization');
        $reporter = $this->createUser($ownOrganizationId, 'reporter');
        $ownSiteId = $this->createSite($ownOrganizationId, 'Reporter Site');
        $ownAssetId = $this->createAsset($ownOrganizationId, $ownSiteId, 'OWN-001');
        DB::table('assets')->where('id', $ownAssetId)
            ->update(['serial_number' => 'PRIVATE-SERIAL']);
        $foreignAssetId = $this->createAsset(
            $foreignOrganizationId,
            $this->createSite($foreignOrganizationId, 'Foreign Site'),
            'FOREIGN-002',
        );

        $ownServiceId = DB::table('critical_services')->insertGetId([
            'organization_id' => $ownOrganizationId,
            'name' => 'Own Service',
            'criticality' => 'important',
        ]);
        $foreignServiceId = DB::table('critical_services')->insertGetId([
            'organization_id' => $foreignOrganizationId,
            'name' => 'Foreign Service',
            'criticality' => 'critical',
        ]);
        DB::table('asset_service')->insert([
            ['asset_id' => $ownAssetId, 'service_id' => $ownServiceId],
            ['asset_id' => $ownAssetId, 'service_id' => $foreignServiceId],
        ]);

        $this->actingAs($reporter, 'web')
            ->getJson("/api/assets/{$ownAssetId}")
            ->assertOk()
            ->assertJsonPath('data.id', $ownAssetId)
            ->assertJsonPath('data.site.id', $ownSiteId)
            ->assertJsonCount(1, 'data.critical_services')
            ->assertJsonPath('data.critical_services.0.id', $ownServiceId)
            ->assertJsonMissingPath('data.serial_number')
            ->assertJsonMissing(['name' => 'Foreign Service']);

        $this->getJson("/api/assets/{$foreignAssetId}")
            ->assertNotFound();
    }

    public function test_reporter_cannot_read_asset_with_foreign_site_link(): void
    {
        $ownOrganizationId = $this->createOrganization('Own Site Scope Organization');
        $foreignOrganizationId = $this->createOrganization('Foreign Site Scope Organization');
        $reporter = $this->createUser($ownOrganizationId, 'reporter');
        $foreignSiteId = $this->createSite($foreignOrganizationId, 'Foreign Site');
        $assetId = $this->createAsset($ownOrganizationId, $foreignSiteId, 'MISLINKED-001');

        $this->actingAs($reporter, 'web')
            ->getJson('/api/assets')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/assets/{$assetId}")
            ->assertNotFound();
    }

    public function test_reporter_cannot_create_or_update_assets(): void
    {
        $organizationId = $this->createOrganization('Reporter Write Organization');
        $reporter = $this->createUser($organizationId, 'reporter');
        $siteId = $this->createSite($organizationId, 'Reporter Write Site');
        $assetId = $this->createAsset($organizationId, $siteId, 'EXISTING-001');

        $this->actingAs($reporter, 'web')
            ->postJson('/api/assets', [
                'name' => 'Blocked Asset',
                'code' => 'BLOCKED-001',
                'type' => 'Machine',
                'site_id' => $siteId,
                'status' => 'operational',
            ])
            ->assertForbidden();

        $this->patchJson("/api/assets/{$assetId}", [
            'name' => 'Blocked Update',
        ])->assertForbidden();

        $this->assertDatabaseMissing('assets', ['code' => 'BLOCKED-001']);
        $this->assertDatabaseHas('assets', ['id' => $assetId, 'name' => 'Test Asset']);
    }

    public function test_technician_remains_forbidden_and_inactive_reporter_is_forbidden(): void
    {
        $organizationId = $this->createOrganization('Read Role Organization');
        $siteId = $this->createSite($organizationId, 'Read Role Site');
        $assetId = $this->createAsset($organizationId, $siteId, 'ROLE-001');
        $technician = $this->createUser($organizationId, 'technician');
        $inactiveReporter = $this->createUser($organizationId, 'reporter', 'inactive');

        $this->actingAs($technician, 'web');
        $this->getJson('/api/assets')->assertForbidden();
        $this->getJson("/api/assets/{$assetId}")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($inactiveReporter, 'web');
        $this->getJson('/api/assets')->assertForbidden();
        $this->getJson("/api/assets/{$assetId}")->assertForbidden();
    }

    public function test_guest_cannot_view_asset_details(): void
    {
        $organizationId = $this->createOrganization('Guest Details Organization');
        $assetId = $this->createAsset(
            $organizationId,
            $this->createSite($organizationId, 'Guest Site'),
            'GUEST-001',
        );

        $this->getJson("/api/assets/{$assetId}")->assertUnauthorized();
    }

    public function test_maintenance_manager_can_create_asset_for_own_organization(): void
    {
        $organizationId = $this->createOrganization('Asset Organization');
        $user = $this->createUser(organizationId: $organizationId);
        $siteId = $this->createSite($organizationId, 'Main Site');

        $response = $this->actingAs($user, 'web')
            ->postJson('/api/assets', [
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
            ->postJson('/api/assets', [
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
            ->postJson('/api/assets', [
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
            ->postJson('/api/assets', [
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
            ->postJson('/api/assets', $payload)
            ->assertCreated();

        $this->postJson('/api/assets', $payload)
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
            ->postJson('/api/assets', [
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
            ->getJson("/api/assets/{$otherAssetId}")
            ->assertNotFound();

        $this->patchJson("/api/assets/{$otherAssetId}", [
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
            ->patchJson("/api/assets/{$assetId}", [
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
            ->patchJson("/api/assets/{$assetId}", [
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
            ->patchJson("/api/assets/{$assetId}", [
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
        DB::table('assets')->where('id', $assetId)
            ->update(['serial_number' => 'MANAGER-SERIAL']);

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
            ->getJson("/api/assets/{$assetId}")
            ->assertOk()
            ->assertJsonPath('data.id', $assetId)
            ->assertJsonPath('data.code', 'DETAILS-001')
            ->assertJsonPath('data.serial_number', 'MANAGER-SERIAL')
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
            ->patchJson("/api/assets/{$assetId}", [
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
            ->getJson("/api/assets/{$assetId}")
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
