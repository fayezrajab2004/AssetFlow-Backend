<?php

namespace Tests\Feature\Dashboard;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_sees_only_organization_counts_from_current_records(): void
    {
        [$manager, $reporter, $firstAsset] = $this->makeContext();
        $secondAsset = $this->makeAsset($manager->organization_id);
        $openIssue = Issue::factory()->forReporter($reporter, $firstAsset)->create();
        $progressIssue = Issue::factory()->forReporter($reporter, $firstAsset)->create();
        $completedIssue = Issue::factory()->forReporter($reporter, $secondAsset)->create();
        Issue::factory()->forReporter($reporter, $secondAsset)->create();
        $this->makeWorkOrder($openIssue, $manager, 'open');
        $this->makeWorkOrder($progressIssue, $manager, 'in_progress');
        $this->makeWorkOrder($completedIssue, $manager, 'completed');

        [$foreignManager, $foreignReporter, $foreignAsset] = $this->makeContext();
        $foreignIssue = Issue::factory()->forReporter($foreignReporter, $foreignAsset)->create();
        $this->makeWorkOrder($foreignIssue, $foreignManager, 'completed');
        $this->makeAsset($manager->organization_id, $foreignManager->organization_id);

        $this->actingAs($manager, 'web')
            ->getJson("/api/dashboard/overview?organization_id={$foreignManager->organization_id}")
            ->assertOk()
            ->assertExactJson(['data' => [
                'total_assets' => 2,
                'total_issues' => 4,
                'active_work_orders' => 2,
                'completed_work_orders' => 1,
            ]]);

        $this->getJson('/api/assets')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/issues')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/work-orders')->assertOk()->assertJsonCount(3, 'data');

        $this->assertDatabaseCount('work_orders', 4);
    }

    public function test_empty_organization_has_zero_counts(): void
    {
        $organization = new Organization;
        $organization->name = 'Empty Organization';
        $organization->save();
        $manager = $this->makeUser('maintenance_manager', $organization->id);

        $this->actingAs($manager, 'web')
            ->getJson('/api/dashboard/overview')
            ->assertOk()
            ->assertExactJson(['data' => [
                'total_assets' => 0,
                'total_issues' => 0,
                'active_work_orders' => 0,
                'completed_work_orders' => 0,
            ]]);
    }

    public function test_dashboard_requires_an_active_manager(): void
    {
        $this->getJson('/api/dashboard/overview')->assertUnauthorized();

        [$manager, $reporter] = $this->makeContext();
        $this->app['auth']->forgetGuards();
        $this->actingAs($reporter, 'web')
            ->getJson('/api/dashboard/overview')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $technician = $this->makeUser('technician', $manager->organization_id);
        $this->actingAs($technician, 'web')
            ->getJson('/api/dashboard/overview')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $manager->status = 'inactive';
        $manager->save();
        $this->actingAs($manager, 'web')
            ->getJson('/api/dashboard/overview')->assertForbidden();
    }

    /** @return array{User, User, Asset} */
    private function makeContext(): array
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        $manager = $this->makeUser('maintenance_manager', $organization->id);
        $reporter = $this->makeUser('reporter', $organization->id);

        return [$manager, $reporter, $this->makeAsset($organization->id)];
    }

    private function makeUser(string $role, int $organizationId): User
    {
        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function makeAsset(int $organizationId, ?int $siteOrganizationId = null): Asset
    {
        $site = Site::create([
            'organization_id' => $siteOrganizationId ?? $organizationId,
            'name' => 'Site '.uniqid(),
        ]);
        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Asset '.uniqid(),
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $organizationId;
        $asset->save();

        return $asset;
    }

    private function makeWorkOrder(Issue $issue, User $manager, string $status): void
    {
        DB::table('work_orders')->insert([
            'organization_id' => $manager->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'status' => $status,
            'started_at' => $status === 'open' ? null : now(),
            'completed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
