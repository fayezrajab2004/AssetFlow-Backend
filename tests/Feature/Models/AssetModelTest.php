<?php

namespace Tests\Feature\Models;

use App\Enums\AssetStatus;
use App\Models\Asset;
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
}
