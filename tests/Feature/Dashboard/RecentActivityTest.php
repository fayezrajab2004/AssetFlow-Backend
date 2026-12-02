<?php

namespace Tests\Feature\Dashboard;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecentActivityTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/dashboard/recent-activity';

    public function test_guest_cannot_read_recent_activity(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
    }

    public function test_only_active_maintenance_managers_can_read_recent_activity(): void
    {
        [$manager, $reporter] = $this->makeContext();
        $technician = User::factory()->create([
            'organization_id' => $manager->organization_id,
            'role' => 'technician',
            'status' => 'active',
        ]);
        $inactiveManager = User::factory()->create([
            'organization_id' => $manager->organization_id,
            'role' => 'maintenance_manager',
            'status' => 'inactive',
        ]);

        foreach ([$reporter, $technician, $inactiveManager] as $user) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($user, 'web')->getJson(self::PATH)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web')->getJson(self::PATH)->assertOk();
    }

    public function test_empty_activity_returns_an_empty_data_array(): void
    {
        [$manager] = $this->makeContext();

        $this->actingAs($manager, 'web')
            ->getJson(self::PATH)
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_mixed_activity_returns_the_expected_fields_in_event_timestamp_order(): void
    {
        [$manager, $reporter, $firstAsset] = $this->makeContext();
        $secondAsset = $this->makeAsset($manager->organization_id, $firstAsset->site_id, 'Cooling fan');

        $newIssue = Issue::factory()->forReporter($reporter, $secondAsset)->create([
            'created_at' => '2026-11-20 10:00:00',
        ]);
        $oldIssue = Issue::factory()->forReporter($reporter, $firstAsset)->create([
            'created_at' => '2026-11-18 10:00:00',
            'updated_at' => '2026-11-25 10:00:00',
        ]);
        $order = $this->makeOrder($manager, $oldIssue, [
            'completed_at' => '2026-11-21 10:00:00',
        ]);
        $order->created_at = '2026-11-19 10:00:00';
        $order->save();

        $this->actingAs($manager, 'web')
            ->getJson(self::PATH)
            ->assertOk()
            ->assertExactJson(['data' => [
                [
                    'type' => 'work_order_completed',
                    'id' => $order->id,
                    'issue_id' => $oldIssue->id,
                    'asset_id' => $firstAsset->id,
                    'asset_name' => $firstAsset->name,
                    'occurred_at' => '2026-11-21T10:00:00.000000Z',
                ],
                [
                    'type' => 'issue_created',
                    'id' => $newIssue->id,
                    'issue_id' => $newIssue->id,
                    'asset_id' => $secondAsset->id,
                    'asset_name' => $secondAsset->name,
                    'occurred_at' => '2026-11-20T10:00:00.000000Z',
                ],
                [
                    'type' => 'issue_created',
                    'id' => $oldIssue->id,
                    'issue_id' => $oldIssue->id,
                    'asset_id' => $firstAsset->id,
                    'asset_name' => $firstAsset->name,
                    'occurred_at' => '2026-11-18T10:00:00.000000Z',
                ],
            ]]);
    }

    public function test_activity_excludes_foreign_records_and_ignores_a_requested_organization(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        [$foreignManager, $foreignReporter, $foreignAsset] = $this->makeContext('Foreign');

        $ownIssues = Issue::factory()->forReporter($reporter, $asset)->count(2)
            ->create(['created_at' => '2026-11-18 10:00:00']);
        $ownOrder = $this->makeOrder($manager, $ownIssues[0], ['completed_at' => '2026-11-19 10:00:00']);
        $this->makeOrder($foreignManager, $ownIssues[1]);

        $foreignIssues = Issue::factory()->forReporter($foreignReporter, $foreignAsset)->count(2)
            ->create(['created_at' => '2026-11-20 10:00:00']);
        $this->makeOrder($foreignManager, $foreignIssues[0]);
        $this->makeOrder($manager, $foreignIssues[1]);

        $issueWithForeignAsset = Issue::factory()->forReporter($reporter, $asset)
            ->create(['created_at' => '2026-11-20 10:00:00']);
        $issueWithForeignAsset->update(['asset_id' => $foreignAsset->id]);
        $this->makeOrder($manager, $issueWithForeignAsset);

        $assetWithForeignSite = $this->makeAsset($manager->organization_id, $foreignAsset->site_id, 'Asset with foreign site');
        $issueWithForeignSite = Issue::factory()->forReporter($reporter, $assetWithForeignSite)
            ->create(['created_at' => '2026-11-20 10:00:00']);
        $this->makeOrder($manager, $issueWithForeignSite);

        $this->actingAs($manager, 'web');
        foreach ([self::PATH, self::PATH.'?organization_id='.$foreignManager->organization_id] as $path) {
            $this->getJson($path)
                ->assertOk()
                ->assertJsonCount(3, 'data')
                ->assertJsonPath('data.0.type', 'work_order_completed')
                ->assertJsonPath('data.0.id', $ownOrder->id)
                ->assertJsonPath('data.1.type', 'issue_created')
                ->assertJsonPath('data.1.id', $ownIssues[1]->id)
                ->assertJsonPath('data.2.type', 'issue_created')
                ->assertJsonPath('data.2.id', $ownIssues[0]->id);
        }
    }

    public function test_tied_activities_use_type_then_descending_id_and_respect_the_global_limit(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $timestamp = '2026-11-20 10:00:00';
        $issues = Issue::factory()->forReporter($reporter, $asset)->count(3)
            ->create(['created_at' => $timestamp]);
        $this->makeOrder($manager, $issues[0], ['completed_at' => $timestamp]);
        $secondOrder = $this->makeOrder($manager, $issues[1], ['completed_at' => $timestamp]);
        $thirdOrder = $this->makeOrder($manager, $issues[2], ['completed_at' => $timestamp]);

        $response = $this->actingAs($manager, 'web')
            ->getJson(self::PATH)
            ->assertOk()
            ->assertJsonCount(5, 'data');

        $this->assertSame(
            ['issue_created', 'issue_created', 'issue_created', 'work_order_completed', 'work_order_completed'],
            array_column($response->json('data'), 'type'),
        );
        $this->assertSame(
            [$issues[2]->id, $issues[1]->id, $issues[0]->id, $thirdOrder->id, $secondOrder->id],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_all_five_activities_can_come_from_either_source(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $issues = Issue::factory()->forReporter($reporter, $asset)->count(6)
            ->create(['created_at' => '2026-11-18 10:00:00']);

        $response = $this->actingAs($manager, 'web')->getJson(self::PATH)->assertOk()->assertJsonCount(5, 'data');
        $this->assertSame(array_fill(0, 5, 'issue_created'), array_column($response->json('data'), 'type'));
        $this->assertSame(
            [$issues[5]->id, $issues[4]->id, $issues[3]->id, $issues[2]->id, $issues[1]->id],
            array_column($response->json('data'), 'id'),
        );

        $orders = [];
        foreach ($issues as $issue) {
            $orders[] = $this->makeOrder($manager, $issue);
        }

        $response = $this->getJson(self::PATH)->assertOk()->assertJsonCount(5, 'data');
        $this->assertSame(array_fill(0, 5, 'work_order_completed'), array_column($response->json('data'), 'type'));
        $this->assertSame(
            [$orders[5]->id, $orders[4]->id, $orders[3]->id, $orders[2]->id, $orders[1]->id],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_null_timestamps_and_non_completed_orders_are_excluded_from_partial_results(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $issues = Issue::factory()->forReporter($reporter, $asset)->count(4)
            ->create(['created_at' => '2026-11-18 10:00:00']);
        DB::table('issues')->whereIn('id', [$issues[1]->id, $issues[2]->id, $issues[3]->id])
            ->update(['created_at' => null]);

        $this->makeOrder($manager, $issues[0], ['completed_at' => null]);
        $this->makeOrder($manager, $issues[1], ['status' => 'open']);
        $this->makeOrder($manager, $issues[2], ['status' => 'in_progress']);
        $completedOrder = $this->makeOrder($manager, $issues[3]);

        $this->actingAs($manager, 'web')
            ->getJson(self::PATH)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'work_order_completed')
            ->assertJsonPath('data.0.id', $completedOrder->id)
            ->assertJsonPath('data.1.type', 'issue_created')
            ->assertJsonPath('data.1.id', $issues[0]->id);
    }

    public function test_get_does_not_modify_source_records(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $issue = Issue::factory()->forReporter($reporter, $asset)
            ->create(['created_at' => '2026-11-18 10:00:00']);
        $this->makeOrder($manager, $issue);

        $before = [];
        foreach (['issues', 'work_orders', 'assets', 'sites'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        $this->actingAs($manager, 'web')
            ->getJson(self::PATH)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        foreach ($before as $table => $rows) {
            $this->assertEquals($rows, DB::table($table)->orderBy('id')->get()->all());
        }
    }

    /** @return array{User, User, Asset} */
    private function makeContext(string $name = 'Maintenance'): array
    {
        $organization = new Organization;
        $organization->name = $name;
        $organization->save();

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
        $reporter = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'reporter',
            'status' => 'active',
        ]);
        $site = Site::create(['organization_id' => $organization->id, 'name' => $name.' site']);
        $asset = $this->makeAsset($organization->id, $site->id, $name.' pump');

        return [$manager, $reporter, $asset];
    }

    private function makeAsset(int $organizationId, int $siteId, string $name): Asset
    {
        $asset = new Asset([
            'site_id' => $siteId,
            'name' => $name,
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $organizationId;
        $asset->save();

        return $asset;
    }

    private function makeOrder(User $manager, Issue $issue, array $attributes = []): WorkOrder
    {
        return WorkOrder::create([
            'organization_id' => $manager->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'status' => 'completed',
            'completed_at' => '2026-11-21 10:00:00',
            ...$attributes,
        ]);
    }
}
