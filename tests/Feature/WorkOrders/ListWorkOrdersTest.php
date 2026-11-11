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
        $response->assertJsonPath('meta.total', 1);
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
            ->assertJsonPath('meta.total', 0);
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

    public function test_pagination_returns_fifteen_then_remaining_work_orders_without_duplicates(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $workOrders = $this->makeWorkOrders($manager, 17);
        $expectedIds = array_reverse(array_column($workOrders, 'id'));
        $this->actingAs($manager, 'web');

        $first = $this->getJson('/api/work-orders')
            ->assertOk()
            ->assertExactJsonStructure(['data', 'links', 'meta'])
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 17);

        $second = $this->getJson('/api/work-orders?page=2')
            ->assertOk()
            ->assertExactJsonStructure(['data', 'links', 'meta'])
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 17);

        $firstIds = array_column($first->json('data'), 'id');
        $secondIds = array_column($second->json('data'), 'id');
        $this->assertSame(array_slice($expectedIds, 0, 15), $firstIds);
        $this->assertSame(array_slice($expectedIds, 15), $secondIds);
        $this->assertSame($expectedIds, array_merge($firstIds, $secondIds));
        $this->assertCount(17, array_unique(array_merge($firstIds, $secondIds)));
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
