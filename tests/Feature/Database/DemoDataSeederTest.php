<?php

namespace Tests\Feature\Database;

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'demo.manager_email' => 'manager@assetflow.test',
            'demo.manager_password' => 'local-demo-password',
        ]);
    }

    public function test_demo_data_is_complete_and_consistent(): void
    {
        $this->seed(DatabaseSeeder::class);

        $organization = DB::table('organizations')
            ->where('name', 'AssetFlow Demo Organization')
            ->first();

        $this->assertNotNull($organization);
        $this->assertDatabaseHas('users', [
            'organization_id' => $organization->id,
            'email' => 'manager@assetflow.test',
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $passwordHash = DB::table('users')
            ->where('email', 'manager@assetflow.test')
            ->value('password');

        $this->assertTrue(Hash::check('local-demo-password', $passwordHash));
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('sites', 2);
        $this->assertDatabaseCount('assets', 3);
        $this->assertDatabaseCount('critical_services', 3);
        $this->assertDatabaseCount('asset_service', 6);

        $this->assertSame(0, DB::table('assets')
            ->join('sites', 'sites.id', '=', 'assets.site_id')
            ->whereColumn('assets.organization_id', '!=', 'sites.organization_id')
            ->count());

        $this->assertSame(0, DB::table('asset_service')
            ->join('assets', 'assets.id', '=', 'asset_service.asset_id')
            ->join('critical_services', 'critical_services.id', '=', 'asset_service.service_id')
            ->whereColumn('assets.organization_id', '!=', 'critical_services.organization_id')
            ->count());
    }

    public function test_demo_seeder_can_be_run_again_without_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('sites', 2);
        $this->assertDatabaseCount('assets', 3);
        $this->assertDatabaseCount('critical_services', 3);
        $this->assertDatabaseCount('asset_service', 6);
    }

    public function test_demo_data_cannot_be_seeded_in_production(): void
    {
        $previousEnvironment = app()->environment();
        app()->detectEnvironment(fn (): string => 'production');

        try {
            (new DatabaseSeeder)->run();
            $this->assertDatabaseCount('organizations', 0);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('DemoDataSeeder cannot run in production.');
            (new DemoDataSeeder)->run();
        } finally {
            app()->detectEnvironment(fn (): string => $previousEnvironment);
        }
    }
}
