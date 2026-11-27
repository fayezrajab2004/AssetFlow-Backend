<?php

namespace Tests\Feature\WorkOrders;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MaintenanceHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_completed_orders_for_the_asset_and_organization_are_returned(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $asset = $this->makeAsset($manager->organization_id);
        $older = $this->makeOrder($manager, $reporter, $asset, [
            'completed_at' => '2026-11-19 10:00:00',
        ]);
        $newer = $this->makeOrder($manager, $reporter, $asset, [
            'completed_at' => '2026-11-20 10:00:00',
        ]);
        $this->makeOrder($manager, $reporter, $asset, ['status' => 'open']);
        $this->makeOrder($manager, $reporter, $asset, ['status' => 'in_progress']);
        $this->makeOrder($manager, $reporter, $this->makeAsset($manager->organization_id));

        $foreignManager = $this->makeUser('maintenance_manager');
        $foreignReporter = $this->makeUser('reporter', $foreignManager->organization_id);
        $this->makeOrder(
            $foreignManager,
            $foreignReporter,
            $this->makeAsset($foreignManager->organization_id),
        );

        $foreignIssue = $this->makeOrder($manager, $reporter, $asset);
        DB::table('issues')->where('id', $foreignIssue->issue_id)
            ->update(['organization_id' => $foreignManager->organization_id]);
        $foreignOrder = $this->makeOrder($manager, $reporter, $asset);
        DB::table('work_orders')->where('id', $foreignOrder->id)
            ->update(['organization_id' => $foreignManager->organization_id]);

        $response = $this->actingAs($manager, 'web')
            ->getJson($this->path($asset))
            ->assertOk()
            ->assertExactJsonStructure(['data', 'links', 'meta'])
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.issue_id', $newer->issue_id)
            ->assertJsonPath('data.0.technician_id', null)
            ->assertJsonPath('data.0.technician_name', null)
            ->assertJsonPath('meta.per_page', 20);

        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
    }

    public function test_authentication_roles_and_asset_boundaries(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $asset = $this->makeAsset($manager->organization_id);
        $foreignManager = $this->makeUser('maintenance_manager');
        $foreignAsset = $this->makeAsset($foreignManager->organization_id);
        $wrongSiteAsset = $this->makeAsset(
            $manager->organization_id,
            $foreignManager->organization_id,
        );

        $this->getJson($this->path($asset))->assertUnauthorized();

        foreach (['reporter', 'technician'] as $role) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->makeUser($role, $manager->organization_id), 'web')
                ->getJson($this->path($asset))
                ->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web');
        $this->getJson('/api/assets/999999/maintenance-history')->assertNotFound();
        $this->getJson($this->path($foreignAsset))->assertNotFound();
        $this->getJson($this->path($wrongSiteAsset))->assertNotFound();
    }

    public function test_empty_history_has_the_existing_cursor_envelope(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $asset = $this->makeAsset($manager->organization_id);

        $this->actingAs($manager, 'web')
            ->getJson($this->path($asset))
            ->assertOk()
            ->assertExactJsonStructure(['data', 'links', 'meta'])
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('links.next', null)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonMissingPath('meta.total');
    }

    public function test_nullable_fields_and_inactive_technician_are_returned_without_foreign_technician_data(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $asset = $this->makeAsset($manager->organization_id);
        $inactive = $this->makeUser('technician', $manager->organization_id, 'inactive');
        $own = $this->makeOrder($manager, $reporter, $asset, [
            'assigned_to' => $inactive->id,
            'diagnosis' => null,
            'repair_notes' => null,
            'completed_at' => null,
        ]);
        $foreign = $this->makeUser('technician');
        $foreignOrder = $this->makeOrder($manager, $reporter, $asset, [
            'assigned_to' => $foreign->id,
            'completed_at' => null,
        ]);

        $response = $this->actingAs($manager, 'web')
            ->getJson($this->path($asset))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame($inactive->id, $rows[$own->id]['technician_id']);
        $this->assertSame($inactive->name, $rows[$own->id]['technician_name']);
        $this->assertNull($rows[$own->id]['diagnosis']);
        $this->assertNull($rows[$own->id]['repair_notes']);
        $this->assertNull($rows[$own->id]['completed_at']);
        $this->assertNull($rows[$foreignOrder->id]['technician_id']);
        $this->assertNull($rows[$foreignOrder->id]['technician_name']);
        $response->assertDontSee($foreign->name);
        $this->assertNotContains($foreign->id, array_column($response->json('data'), 'technician_id'));
    }

    public function test_cursor_pages_keep_timestamp_ties_and_null_timestamps_without_gaps(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $asset = $this->makeAsset($manager->organization_id);
        $tieLow = $this->makeOrder($manager, $reporter, $asset);
        $tieHigh = $this->makeOrder($manager, $reporter, $asset);
        $newest = $this->makeOrder($manager, $reporter, $asset, [
            'completed_at' => '2026-11-21 10:00:00',
        ]);
        $nullLow = $this->makeOrder($manager, $reporter, $asset, ['completed_at' => null]);
        $nullMiddle = $this->makeOrder($manager, $reporter, $asset, ['completed_at' => null]);
        $nullHigh = $this->makeOrder($manager, $reporter, $asset, ['completed_at' => null]);
        $expected = [
            $newest->id, $tieHigh->id, $tieLow->id,
            $nullHigh->id, $nullMiddle->id, $nullLow->id,
        ];

        $this->actingAs($manager, 'web');
        $url = $this->path($asset).'?per_page=2';
        $actual = [];
        $secondPage = null;

        for ($page = 1; $page <= 3; $page++) {
            $response = $this->getJson($url)
                ->assertOk()
                ->assertExactJsonStructure(['data', 'links', 'meta'])
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('meta.per_page', 2);
            $actual = array_merge($actual, array_column($response->json('data'), 'id'));
            if ($page === 2) {
                $secondPage = $response;
            }
            $url = $response->json('links.next');
            if ($page < 3) {
                $this->assertNotNull($url);
            }
        }

        $this->assertNull($url);
        $this->assertSame($expected, $actual);
        $this->assertCount(6, array_unique($actual));
        $this->assertNotNull($secondPage->json('links.prev'));
        $this->getJson($secondPage->json('links.prev'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $newest->id)
            ->assertJsonPath('data.1.id', $tieHigh->id);
    }

    public function test_invalid_pagination_is_rejected_and_maximum_page_size_is_accepted(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $asset = $this->makeAsset($manager->organization_id);
        $this->actingAs($manager, 'web');

        foreach (['0', '101', 'abc', '1.5'] as $value) {
            $this->getJson($this->path($asset)."?per_page={$value}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors('per_page');
        }
        $this->getJson($this->path($asset).'?cursor[]=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cursor');
        $this->getJson($this->path($asset).'?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);
    }

    public function test_get_does_not_modify_existing_records(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $asset = $this->makeAsset($manager->organization_id);
        $this->makeOrder($manager, $reporter, $asset);
        $before = collect(['assets', 'issues', 'work_orders'])
            ->mapWithKeys(fn (string $table) => [
                $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            ])->all();

        $this->actingAs($manager, 'web')
            ->getJson($this->path($asset))
            ->assertOk();

        foreach ($before as $table => $rows) {
            $after = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            $this->assertSame($rows, $after);
        }
    }

    private function path(Asset $asset): string
    {
        return "/api/assets/{$asset->id}/maintenance-history";
    }

    private function makeUser(string $role, ?int $organizationId = null, string $status = 'active'): User
    {
        if ($organizationId === null) {
            $organization = new Organization;
            $organization->name = 'Organization '.uniqid();
            $organization->save();
            $organizationId = $organization->id;
        }

        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => $status,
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

    private function makeOrder(User $manager, User $reporter, Asset $asset, array $attributes = []): WorkOrder
    {
        $issue = Issue::factory()->forReporter($reporter, $asset)->create();

        return WorkOrder::create([
            'organization_id' => $manager->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'status' => 'completed',
            'diagnosis' => 'Existing diagnosis',
            'repair_notes' => 'Existing repair notes',
            'completed_at' => '2026-11-20 10:00:00',
            ...$attributes,
        ]);
    }
}
