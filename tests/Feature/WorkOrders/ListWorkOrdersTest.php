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

class ListWorkOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_list_work_orders_in_their_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrder = $this->makeWorkOrders($manager, 1)[0];

        $this->actingAs($manager, 'web')
            ->getJson('/api/work-orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $workOrder->id)
            ->assertJsonPath('data.0.issue_id', $workOrder->issue_id)
            ->assertJsonPath('data.0.organization_id', $manager->organization_id)
            ->assertJsonPath('data.0.created_by', $manager->id)
            ->assertJsonPath('data.0.status', 'open');
    }

    public function test_work_orders_from_other_organizations_are_excluded(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $own = $this->makeWorkOrders($manager, 1)[0];
        $foreignManager = $this->makeUser('maintenance_manager');
        $foreign = $this->makeWorkOrders($foreignManager, 1)[0];

        $response = $this->actingAs($manager, 'web')
            ->getJson('/api/work-orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);

        $this->assertNotContains($foreign->id, array_column($response->json('data'), 'id'));
        $response->assertJsonMissingPath('meta.total');
    }

    public function test_guest_cannot_list_work_orders(): void
    {
        $this->getJson('/api/work-orders')->assertUnauthorized();
    }

    public function test_technician_cannot_list_work_orders(): void
    {
        $technician = $this->makeUser('technician');

        $this->actingAs($technician, 'web')
            ->getJson('/api/work-orders')
            ->assertForbidden();
    }

    public function test_reporter_cannot_list_work_orders(): void
    {
        $reporter = $this->makeUser('reporter');

        $this->actingAs($reporter, 'web')
            ->getJson('/api/work-orders')
            ->assertForbidden();
    }

    public function test_manager_with_no_work_orders_receives_an_empty_data_array(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        $this->actingAs($manager, 'web')
            ->getJson('/api/work-orders')
            ->assertOk()
            ->assertExactJsonStructure(['data', 'links', 'meta'])
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('links.next', null)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonMissingPath('meta.total');
    }

    public function test_work_orders_are_ordered_by_id_descending(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrders = $this->makeWorkOrders($manager, 3);

        $response = $this->actingAs($manager, 'web')
            ->getJson('/api/work-orders')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertSame(
            array_reverse(array_column($workOrders, 'id')),
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_cursor_pagination_returns_twenty_then_remaining_work_orders_without_duplicates(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrders = $this->makeWorkOrders($manager, 23);
        $expectedIds = array_reverse(array_column($workOrders, 'id'));
        $this->actingAs($manager, 'web');

        $first = $this->getJson('/api/work-orders')
            ->assertOk()
            ->assertExactJsonStructure(['data', 'links', 'meta'])
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('links.first', null)
            ->assertJsonPath('links.last', null)
            ->assertJsonPath('links.prev', null)
            ->assertJsonPath('meta.prev_cursor', null)
            ->assertJsonMissingPath('meta.total')
            ->assertJsonMissingPath('meta.current_page')
            ->assertJsonMissingPath('meta.last_page');

        $this->assertNotNull($first->json('meta.next_cursor'));
        $this->assertStringContainsString('cursor=', $first->json('links.next'));

        $second = $this->getJson($first->json('links.next'))
            ->assertOk()
            ->assertExactJsonStructure(['data', 'links', 'meta'])
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('links.next', null)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonMissingPath('meta.total')
            ->assertJsonMissingPath('meta.current_page')
            ->assertJsonMissingPath('meta.last_page');

        $this->assertNotNull($second->json('meta.prev_cursor'));
        $this->assertStringContainsString('cursor=', $second->json('links.prev'));

        $firstIds = array_column($first->json('data'), 'id');
        $secondIds = array_column($second->json('data'), 'id');
        $this->assertSame(array_slice($expectedIds, 0, 20), $firstIds);
        $this->assertSame(array_slice($expectedIds, 20), $secondIds);
        $this->assertSame($expectedIds, array_merge($firstIds, $secondIds));
        $this->assertCount(23, array_unique(array_merge($firstIds, $secondIds)));
    }

    public function test_invalid_per_page_and_cursor_values_are_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $this->actingAs($manager, 'web');

        foreach (['0', '101', 'abc', '1.5'] as $value) {
            $this->getJson("/api/work-orders?per_page={$value}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors('per_page');
        }

        $this->getJson('/api/work-orders?cursor[]=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cursor');
    }

    public function test_valid_per_page_values_are_accepted_and_preserved_in_next_link(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $this->makeWorkOrders($manager, 2);
        $this->actingAs($manager, 'web');

        $one = $this->getJson('/api/work-orders?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1);
        $this->assertStringContainsString('per_page=1', $one->json('links.next'));

        $this->getJson('/api/work-orders?per_page=100')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 100);
    }

    public function test_foreign_asset_referenced_by_own_issue_is_not_eager_loaded(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $own = $this->makeWorkOrders($manager, 1)[0];
        $foreignManager = $this->makeUser('maintenance_manager');
        $foreign = $this->makeWorkOrders($foreignManager, 1)[0];
        $foreignAsset = Issue::findOrFail($foreign->issue_id)->asset;
        DB::table('issues')->where('id', $own->issue_id)
            ->update(['asset_id' => $foreignAsset->id]);

        $assetQueries = [];
        DB::listen(function ($query) use (&$assetQueries): void {
            if (str_contains($query->sql, 'from "assets"') || str_contains($query->sql, 'from `assets`')) {
                $assetQueries[] = $query;
            }
        });

        $response = $this->actingAs($manager, 'web')
            ->getJson('/api/work-orders')
            ->assertOk()
            ->assertJsonPath('data.0.id', $own->id);

        $this->assertCount(1, $assetQueries);
        $this->assertStringContainsString('organization_id', $assetQueries[0]->sql);
        $this->assertContains($manager->organization_id, $assetQueries[0]->bindings);
        $response->assertDontSee($foreignAsset->name);
        if (array_key_exists('asset', $response->json('data.0'))) {
            $response->assertJsonPath('data.0.asset', null);
        }
    }

    public function test_listing_does_not_modify_work_order_records(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrder = $this->makeWorkOrders($manager, 1)[0];
        $workOrder->update(['diagnosis' => 'Existing diagnosis', 'status' => 'in_progress']);
        $foreignManager = $this->makeUser('maintenance_manager');
        $this->makeWorkOrders($foreignManager, 1);
        $before = DB::table('work_orders')->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();

        $this->actingAs($manager, 'web')
            ->getJson('/api/work-orders')
            ->assertOk();

        $after = DB::table('work_orders')->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();
        $this->assertSame($before, $after);
    }

    private function makeUser(string $role): User
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        return User::factory()->create([
            'organization_id' => $organization->id,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function makeWorkOrders(User $manager, int $count): array
    {
        $reporter = User::factory()->create([
            'organization_id' => $manager->organization_id,
            'role' => 'reporter',
            'status' => 'active',
        ]);
        $site = Site::create([
            'organization_id' => $manager->organization_id,
            'name' => 'Test Site',
        ]);
        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Test Asset',
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $manager->organization_id;
        $asset->save();

        $workOrders = [];
        for ($index = 0; $index < $count; $index++) {
            $issue = Issue::factory()->forReporter($reporter, $asset)->create();
            $workOrders[] = WorkOrder::create([
                'organization_id' => $manager->organization_id,
                'issue_id' => $issue->id,
                'created_by' => $manager->id,
            ]);
        }

        return $workOrders;
    }
}
