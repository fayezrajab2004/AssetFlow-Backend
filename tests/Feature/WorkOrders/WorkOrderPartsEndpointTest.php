<?php

namespace Tests\Feature\WorkOrders;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\SparePart;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderPart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class WorkOrderPartsEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_oversized_work_order_id_returns_not_found(): void
    {
        [, $technician, , , $part] = $this->context();
        $this->actingAs($technician, 'web')
            ->postJson('/api/work-orders/999999999999999999999999999/parts-consumption', [
                'spare_part_id' => $part->id,
                'quantity' => 1,
                'idempotency_key' => 'oversized-id',
            ])->assertNotFound();
    }

    public function test_consumption_deducts_stock_and_records_cost_in_details_and_history(): void
    {
        [$manager, $technician, $asset, $order, $part] = $this->context();
        $this->actingAs($technician, 'web');

        $response = $this->consume($order, $part, 3, 'use-1')
            ->assertCreated()
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('data.site_id', $asset->site_id)
            ->assertJsonPath('data.quantity', 3)
            ->assertJsonPath('data.unit_cost_snapshot', '12.50')
            ->assertJsonPath('data.line_cost', '37.50');

        $this->assertDatabaseHas('site_stocks', [
            'site_id' => $asset->site_id,
            'spare_part_id' => $part->id,
            'quantity' => 5,
        ]);
        $this->assertDatabaseHas('work_order_parts', [
            'id' => $response->json('data.id'),
            'work_order_id' => $order->id,
            'stock_movement_id' => $response->json('data.stock_movement_id'),
            'unit_cost_snapshot' => '12.5',
        ]);

        $this->getJson("/api/work-orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.parts.0.id', $response->json('data.id'))
            ->assertJsonPath('data.parts.0.spare_part_name', 'Filter')
            ->assertJsonPath('data.total_cost', '37.50');

        $order->update(['status' => 'completed', 'completed_at' => now()]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web')
            ->getJson("/api/assets/{$asset->id}/maintenance-history")
            ->assertOk()
            ->assertJsonPath('data.0.parts.0.id', $response->json('data.id'))
            ->assertJsonPath('data.0.total_cost', '37.50');
    }

    public function test_manager_and_technician_complete_a_two_part_repair_through_the_api(): void
    {
        [$manager, $technician, $asset, , $filter] = $this->context();
        $reporter = $this->user($manager->organization_id, 'reporter');
        $issue = Issue::factory()->forReporter($reporter, $asset)->create();
        $belt = Organization::findOrFail($manager->organization_id)->spareParts()->create([
            'code' => 'BELT',
            'name' => 'Belt',
            'unit' => 'piece',
            'reference_unit_cost' => '8.00',
        ]);
        $asset->site->siteStocks()->create([
            'organization_id' => $manager->organization_id,
            'spare_part_id' => $belt->id,
            'quantity' => 4,
        ]);

        $orderId = $this->actingAs($manager, 'web')
            ->postJson('/api/work-orders', ['issue_id' => $issue->id])
            ->assertCreated()->json('data.id');
        $this->patchJson("/api/work-orders/{$orderId}/assign", ['technician_id' => $technician->id])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAs($technician, 'web');
        $this->patchJson("/api/work-orders/{$orderId}/status", ['status' => 'in_progress'])
            ->assertOk();
        $newOrder = WorkOrder::findOrFail($orderId);
        $this->consume($newOrder, $filter, 2, 'filter-use')->assertCreated();
        $this->consume($newOrder, $belt, 1, 'belt-use')->assertCreated();
        $this->patchJson("/api/work-orders/{$orderId}/notes", [
            'diagnosis' => 'Filter and belt worn',
            'repair_notes' => 'Replaced both parts',
        ])->assertOk();
        $this->patchJson("/api/work-orders/{$orderId}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web')
            ->getJson("/api/assets/{$asset->id}/maintenance-history")
            ->assertOk()
            ->assertJsonPath('data.0.total_cost', '33.00')
            ->assertJsonCount(2, 'data.0.parts');
    }

    public function test_replay_after_completion_and_asset_move_returns_the_original_record(): void
    {
        [, $technician, $asset, $order, $part] = $this->context();
        $this->actingAs($technician, 'web');
        $first = $this->consume($order, $part, 3, 'use-1')->assertCreated();

        $newSite = Site::create([
            'organization_id' => $technician->organization_id,
            'name' => 'Moved site',
        ]);
        $asset->update(['site_id' => $newSite->id]);
        $part->update(['reference_unit_cost' => '99.00']);
        $order->update(['status' => 'completed', 'completed_at' => now()]);

        $this->consume($order, $part, 3, 'use-1')
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('data.id', $first->json('data.id'))
            ->assertJsonPath('data.site_id', $first->json('data.site_id'))
            ->assertJsonPath('data.unit_cost_snapshot', '12.50');

        $this->assertDatabaseCount('work_order_parts', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('site_stocks', [
            'site_id' => $first->json('data.site_id'),
            'quantity' => 5,
        ]);
    }

    public function test_a_new_key_can_use_the_same_part_again_with_a_new_price_snapshot(): void
    {
        [, $technician, , $order, $part] = $this->context();
        $this->actingAs($technician, 'web');
        $first = $this->consume($order, $part, 3, 'use-1')->assertCreated();

        $part->update(['reference_unit_cost' => '15.00']);
        $second = $this->consume($order, $part, 2, 'use-2')
            ->assertCreated()
            ->assertJsonPath('data.unit_cost_snapshot', '15.00')
            ->assertJsonPath('data.line_cost', '30.00');

        $this->assertNotSame($first->json('data.stock_movement_id'), $second->json('data.stock_movement_id'));
        $this->assertDatabaseCount('work_order_parts', 2);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->getJson("/api/work-orders/{$order->id}")
            ->assertJsonPath('data.parts.0.unit_cost_snapshot', '12.50')
            ->assertJsonPath('data.total_cost', '67.50');
    }

    public function test_changed_payload_conflicts_and_insufficient_stock_rolls_back(): void
    {
        [, $technician, $asset, $order, $part] = $this->context();
        $this->actingAs($technician, 'web');
        $this->consume($order, $part, 3, 'use-1')->assertCreated();
        $this->consume($order, $part, 2, 'use-1')->assertStatus(409);
        $this->consume($order, $part, 6, 'use-2')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertDatabaseHas('site_stocks', ['site_id' => $asset->site_id, 'quantity' => 5]);
        $this->assertDatabaseCount('work_order_parts', 1);
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_missing_reference_price_keeps_the_cost_unknown_without_blocking_repair(): void
    {
        [, $technician, , $order, $part] = $this->context();
        $part->update(['reference_unit_cost' => null]);
        $this->actingAs($technician, 'web');

        $this->consume($order, $part, 1, 'use-1')
            ->assertCreated()
            ->assertJsonPath('data.unit_cost_snapshot', null)
            ->assertJsonPath('data.line_cost', null);
        $this->getJson("/api/work-orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.total_cost', null);
        $this->assertDatabaseHas('site_stocks', ['spare_part_id' => $part->id, 'quantity' => 7]);
    }

    public function test_roles_tenants_and_external_orders_cannot_consume_parts(): void
    {
        [$manager, $technician, , $order, $part] = $this->context();
        $path = "/api/work-orders/{$order->id}/parts-consumption";
        $payload = ['spare_part_id' => $part->id, 'quantity' => 1, 'idempotency_key' => 'use-1'];
        $this->postJson($path, $payload)->assertUnauthorized();

        $this->actingAs($manager, 'web')->postJson($path, $payload)->assertForbidden();
        $otherTechnician = $this->user($manager->organization_id, 'technician');
        $this->app['auth']->forgetGuards();
        $this->actingAs($otherTechnician, 'web')->postJson($path, $payload)->assertForbidden();

        $foreignOrg = $this->organization('Foreign');
        $foreignTechnician = $this->user($foreignOrg->id, 'technician');
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreignTechnician, 'web')->postJson($path, $payload)->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingAs($technician, 'web');
        $order->update(['maintenance_type' => 'external']);
        $this->postJson($path, $payload)->assertStatus(409);
        $this->assertDatabaseCount('work_order_parts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_invalid_site_or_part_does_not_debit_stock(): void
    {
        [, $technician, $asset, $order, $part] = $this->context();
        $this->actingAs($technician, 'web');
        $foreignOrg = $this->organization('Foreign');
        $foreignPart = $foreignOrg->spareParts()->create(['code' => 'FOREIGN', 'name' => 'Foreign', 'unit' => 'piece']);

        $this->consume($order, $foreignPart, 1, 'use-1')->assertNotFound();
        $foreignSite = $foreignOrg->sites()->create(['name' => 'Foreign site']);
        $asset->update(['site_id' => $foreignSite->id]);
        $this->consume($order, $part, 1, 'use-2')->assertNotFound();

        $this->assertDatabaseCount('work_order_parts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('site_stocks', ['spare_part_id' => $part->id, 'quantity' => 8]);
    }

    public function test_a_failed_record_insert_rolls_back_the_stock_deduction(): void
    {
        [, $technician, $asset, $order, $part] = $this->context();
        WorkOrderPart::creating(function (): never {
            throw new RuntimeException('Cannot write the consumption record.');
        });

        $this->withoutExceptionHandling();
        $this->actingAs($technician, 'web');

        try {
            $this->consume($order, $part, 1, 'use-1');
            $this->fail('The record insert should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cannot write the consumption record.', $exception->getMessage());
        }

        $this->assertDatabaseHas('site_stocks', ['site_id' => $asset->site_id, 'quantity' => 8]);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('work_order_parts', 0);
    }

    private function consume(WorkOrder $order, SparePart $part, int $quantity, string $key)
    {
        return $this->postJson("/api/work-orders/{$order->id}/parts-consumption", [
            'spare_part_id' => $part->id,
            'quantity' => $quantity,
            'idempotency_key' => $key,
        ]);
    }

    private function context(): array
    {
        $organization = $this->organization('Local');
        $manager = $this->user($organization->id, 'maintenance_manager');
        $technician = $this->user($organization->id, 'technician');
        $reporter = $this->user($organization->id, 'reporter');
        $site = $organization->sites()->create(['name' => 'Main']);
        $asset = Asset::forceCreate([
            'organization_id' => $organization->id,
            'site_id' => $site->id,
            'name' => 'Pump',
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
        ]);
        $issue = Issue::factory()->forReporter($reporter, $asset)->create();
        $order = $organization->workOrders()->create([
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);
        $part = $organization->spareParts()->create([
            'code' => 'FILTER',
            'name' => 'Filter',
            'unit' => 'piece',
            'reference_unit_cost' => '12.50',
        ]);
        $site->siteStocks()->create([
            'organization_id' => $organization->id,
            'spare_part_id' => $part->id,
            'quantity' => 8,
        ]);

        return [$manager, $technician, $asset, $order, $part];
    }

    private function organization(string $name): Organization
    {
        $organization = new Organization;
        $organization->name = $name;
        $organization->save();

        return $organization;
    }

    private function user(int $organizationId, string $role): User
    {
        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => 'active',
        ]);
    }
}
