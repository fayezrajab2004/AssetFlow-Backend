<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SprintOneSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_sprint_one_tables_and_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('organizations', [
            'id',
            'name',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('users', [
            'organization_id',
            'role',
            'status',
        ]));

        $this->assertTrue(Schema::hasColumns('sites', [
            'id',
            'organization_id',
            'name',
            'description',
            'location',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('assets', [
            'id',
            'organization_id',
            'site_id',
            'name',
            'code',
            'type',
            'status',
            'description',
            'manufacturer',
            'model',
            'serial_number',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('critical_services', [
            'id',
            'organization_id',
            'name',
            'criticality',
            'description',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('asset_service', [
            'asset_id',
            'service_id',
        ]));

        $this->assertFalse(Schema::hasColumn('asset_service', 'id'));
        $this->assertFalse(Schema::hasColumn('asset_service', 'created_at'));
        $this->assertFalse(Schema::hasColumn('asset_service', 'updated_at'));
    }

    public function test_asset_code_is_unique_inside_an_organization(): void
    {
        [$firstOrganizationId, $firstSiteId] = $this->createOrganizationAndSite('First');
        [$secondOrganizationId, $secondSiteId] = $this->createOrganizationAndSite('Second');

        $this->createAsset($firstOrganizationId, $firstSiteId, 'ASSET-001');
        $this->createAsset($secondOrganizationId, $secondSiteId, 'ASSET-001');

        $this->assertSame(2, DB::table('assets')->where('code', 'ASSET-001')->count());

        $this->expectException(QueryException::class);

        $this->createAsset($firstOrganizationId, $firstSiteId, 'ASSET-001');
    }

    public function test_asset_service_link_cannot_be_duplicated(): void
    {
        [$organizationId, $siteId] = $this->createOrganizationAndSite('Pivot');
        $assetId = $this->createAsset($organizationId, $siteId, 'ASSET-PIVOT');
        $serviceId = $this->createCriticalService($organizationId);

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);

        $this->expectException(QueryException::class);

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);
    }

    public function test_asset_service_link_is_deleted_with_its_asset(): void
    {
        [$organizationId, $siteId] = $this->createOrganizationAndSite('Cascade');
        $assetId = $this->createAsset($organizationId, $siteId, 'ASSET-CASCADE');
        $serviceId = $this->createCriticalService($organizationId);

        DB::table('asset_service')->insert([
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);

        DB::table('assets')->where('id', $assetId)->delete();

        $this->assertDatabaseMissing('asset_service', [
            'asset_id' => $assetId,
            'service_id' => $serviceId,
        ]);
    }

    public function test_organization_with_sites_cannot_be_deleted(): void
    {
        [$organizationId] = $this->createOrganizationAndSite('Restricted');

        $this->expectException(QueryException::class);

        DB::table('organizations')->where('id', $organizationId)->delete();
    }

    /**
     * @return array{int, int}
     */
    private function createOrganizationAndSite(string $suffix): array
    {
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => "Organization {$suffix}",
        ]);

        $siteId = DB::table('sites')->insertGetId([
            'organization_id' => $organizationId,
            'name' => "Site {$suffix}",
        ]);

        return [(int) $organizationId, (int) $siteId];
    }

    private function createAsset(
        int $organizationId,
        int $siteId,
        string $code,
    ): int {
        return (int) DB::table('assets')->insertGetId([
            'organization_id' => $organizationId,
            'site_id' => $siteId,
            'name' => "Asset {$code}",
            'code' => $code,
            'type' => 'equipment',
        ]);
    }

    private function createCriticalService(int $organizationId): int
    {
        return (int) DB::table('critical_services')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'Power Supply',
            'criticality' => 'critical',
        ]);
    }
}
