<?php

namespace Tests\Feature\Models;

use App\Enums\AssetStatus;
use App\Models\Asset;
use App\Models\CriticalService;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AssetModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_status_is_cast_to_the_approved_enum(): void
    {
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'Test Organization',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $siteId = DB::table('sites')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'Main Site',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assetId = DB::table('assets')->insertGetId([
            'organization_id' => $organizationId,
            'site_id' => $siteId,
            'name' => 'Generator',
            'code' => 'GEN-001',
            'type' => 'equipment',
            'status' => 'under_maintenance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $asset = Asset::findOrFail($assetId);

        $this->assertSame(AssetStatus::UnderMaintenance, $asset->status);
    }

    public function test_organization_id_is_not_mass_assignable(): void
    {
        $this->assertFalse((new Asset)->isFillable('organization_id'));
    }

    public function test_asset_and_site_relationships_are_connected(): void
    {
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'Relationship Organization',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $siteId = DB::table('sites')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'Relationship Site',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assetId = DB::table('assets')->insertGetId([
            'organization_id' => $organizationId,
            'site_id' => $siteId,
            'name' => 'Relationship Asset',
            'code' => 'REL-001',
            'type' => 'Machine',
            'status' => 'operational',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $asset = Asset::findOrFail($assetId);
        $site = Site::findOrFail($siteId);

        $this->assertTrue($asset->site->is($site));
        $this->assertTrue($site->assets->contains($asset));
    }

    public function test_asset_and_critical_service_relationships_are_connected(): void
    {
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'Service Relationship Organization',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $siteId = DB::table('sites')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'Service Relationship Site',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assetId = DB::table('assets')->insertGetId([
            'organization_id' => $organizationId,
            'site_id' => $siteId,
            'name' => 'Service Relationship Asset',
            'code' => 'SERVICE-REL-001',
            'type' => 'Machine',
            'status' => 'operational',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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

        $asset = Asset::findOrFail($assetId);
        $service = CriticalService::findOrFail($serviceId);

        $this->assertTrue(
            $asset->criticalServices->contains($service),
        );

        $this->assertTrue(
            $service->assets->contains($asset),
        );
    }
}
