<?php

namespace Tests\Feature\Sites;

use App\Models\Organization;
use App\Models\Site;
use App\Models\SiteStock;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Site $source;

    private Site $destination;

    private SparePart $part;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->makeOrganization('Local');
        $this->destination = $this->organization->sites()->create(['name' => 'Destination']);
        $this->source = $this->organization->sites()->create(['name' => 'Source']);
        $this->part = $this->makePart($this->organization);
    }

    public function test_transfer_updates_both_balances_and_appears_in_each_sites_history(): void
    {
        $manager = $this->makeUser($this->organization);
        $this->actingAs($manager);
        $this->makeStock($this->source, 7, 2);
        $this->makeStock($this->destination, 2, 1);

        $response = $this->postJson('/api/stock-transfers', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.type', 'transfer')
            ->assertJsonPath('data.organization_id', $this->organization->id)
            ->assertJsonPath('data.actor_id', $manager->id)
            ->assertJsonCount(2, 'data.movements')
            ->assertJsonPath('data.movements.0.site_id', $this->source->id)
            ->assertJsonPath('data.movements.0.quantity_change', -3)
            ->assertJsonPath('data.movements.0.quantity_before', 7)
            ->assertJsonPath('data.movements.0.quantity_after', 4)
            ->assertJsonPath('data.movements.1.site_id', $this->destination->id)
            ->assertJsonPath('data.movements.1.quantity_change', 3)
            ->assertJsonPath('data.movements.1.quantity_before', 2)
            ->assertJsonPath('data.movements.1.quantity_after', 5);

        foreach ([$this->source, $this->destination] as $index => $site) {
            $movement = $response->json("data.movements.{$index}");
            $this->assertSame($response->json('data.id'), $movement['stock_operation_id']);
            $this->assertSame($this->part->id, $movement['spare_part_id']);
            $this->getJson("/api/sites/{$site->id}/stock-movements")
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0', $movement);
        }

        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->source->id, 'quantity' => 4, 'minimum_stock_level' => 2]);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->destination->id, 'quantity' => 5, 'minimum_stock_level' => 1]);
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_transfer_creates_a_missing_destination_stock_and_can_empty_the_source(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->makeStock($this->source, 3);

        $this->postJson('/api/stock-transfers', $this->payload())->assertCreated()
            ->assertJsonPath('data.movements.0.quantity_after', 0)
            ->assertJsonPath('data.movements.1.quantity_before', 0)
            ->assertJsonPath('data.movements.1.quantity_after', 3);
        $this->assertDatabaseHas('site_stocks', [
            'organization_id' => $this->organization->id,
            'site_id' => $this->destination->id,
            'spare_part_id' => $this->part->id,
            'quantity' => 3,
            'minimum_stock_level' => 0,
        ]);
        $this->assertDatabaseCount('site_stocks', 2);
    }

    public function test_transfer_with_insufficient_source_stock_rolls_back_without_creating_a_destination(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->makeStock($this->source, 2);

        $this->postJson('/api/stock-transfers', $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->source->id, 'quantity' => 2]);
        $this->assertDatabaseCount('site_stocks', 1);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_transfer_that_would_overflow_destination_stock_preserves_both_balances(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->makeStock($this->source, 5);
        $this->makeStock($this->destination, SiteStock::MAX_QUANTITY);

        $this->postJson('/api/stock-transfers', $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->source->id, 'quantity' => 5]);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->destination->id, 'quantity' => SiteStock::MAX_QUANTITY]);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_transfer_rejects_foreign_source_destination_and_part(): void
    {
        $foreign = $this->makeOrganization('Foreign');
        $foreignSite = $foreign->sites()->create(['name' => 'Foreign site']);
        $foreignPart = $this->makePart($foreign);
        $this->actingAs($this->makeUser($this->organization));
        $this->makeStock($this->source, 4);

        foreach ([['from_site_id' => $foreignSite->id], ['to_site_id' => $foreignSite->id], ['spare_part_id' => $foreignPart->id]] as $change) {
            $this->postJson('/api/stock-transfers', $change + $this->payload())->assertNotFound();
        }

        $this->assertDatabaseCount('site_stocks', 1);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->source->id, 'quantity' => 4]);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_transfer_rejects_the_same_site_and_invalid_input(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->postJson('/api/stock-transfers', ['to_site_id' => $this->source->id] + $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors('to_site_id');
        $this->postJson('/api/stock-transfers', ['quantity' => 0, 'idempotency_key' => ''] + $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors(['quantity', 'idempotency_key']);
        $this->assertDatabaseCount('stock_operations', 0);
    }

    public function test_replay_returns_the_original_transfer_even_after_balances_change(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->makeStock($this->source, 6);
        $original = $this->postJson('/api/stock-transfers', $this->payload())->assertCreated()->json('data');

        $this->postJson("/api/sites/{$this->source->id}/stock-movements", [
            'spare_part_id' => $this->part->id, 'type' => 'stock_out', 'quantity' => 3, 'idempotency_key' => 'later',
        ])->assertCreated();

        $this->postJson('/api/stock-transfers', array_reverse($this->payload(), true))
            ->assertCreated()->assertJsonPath('data', $original);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->source->id, 'quantity' => 0]);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->destination->id, 'quantity' => 3]);
        $this->assertDatabaseCount('stock_operations', 2);
        $this->assertDatabaseCount('stock_movements', 3);
    }

    public function test_transfer_key_conflicts_with_changed_payloads_and_stock_movement_keys(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->makeStock($this->source, 6);
        $this->postJson('/api/stock-transfers', $this->payload())->assertCreated();
        $this->postJson('/api/stock-transfers', ['quantity' => 1] + $this->payload())->assertConflict();
        $this->postJson('/api/stock-transfers', [
            'from_site_id' => $this->destination->id, 'to_site_id' => $this->source->id,
        ] + $this->payload())->assertConflict();

        $url = "/api/sites/{$this->source->id}/stock-movements";
        $movement = ['spare_part_id' => $this->part->id, 'type' => 'stock_in', 'quantity' => 3];
        $this->postJson($url, $movement + ['idempotency_key' => 'transfer-1'])->assertConflict();
        $this->postJson($url, $movement + ['idempotency_key' => 'stock-in-1'])->assertCreated();
        $this->postJson('/api/stock-transfers', ['idempotency_key' => 'stock-in-1'] + $this->payload())->assertConflict();
        $this->assertDatabaseCount('stock_operations', 2);
        $this->assertDatabaseCount('stock_movements', 3);
    }

    public function test_failure_after_the_destination_movement_rolls_back_both_legs_and_allows_retry(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->makeStock($this->source, 5);
        $event = 'eloquent.created: '.StockMovement::class;
        Event::listen($event, function (StockMovement $movement): void {
            if ($movement->quantity_change > 0) {
                throw new RuntimeException('Simulated destination failure');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/stock-transfers', $this->payload());
            $this->fail('The transfer should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated destination failure', $exception->getMessage());
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->source->id, 'quantity' => 5]);
        $this->assertDatabaseCount('site_stocks', 1);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->postJson('/api/stock-transfers', $this->payload())->assertCreated()
            ->assertJsonPath('data.movements.0.quantity_after', 2)
            ->assertJsonPath('data.movements.1.quantity_after', 3);
    }

    #[DataProvider('unauthorizedActors')]
    public function test_transfer_requires_an_active_manager(?string $role, string $status, int $expected): void
    {
        if ($role !== null) {
            $this->actingAs($this->makeUser($this->organization, $role, $status));
        }

        $this->postJson('/api/stock-transfers', $this->payload())->assertStatus($expected);
        $this->assertDatabaseCount('stock_operations', 0);
    }

    public static function unauthorizedActors(): array
    {
        return [
            'guest' => [null, 'active', 401],
            'technician' => ['technician', 'active', 403],
            'reporter' => ['reporter', 'active', 403],
            'inactive manager' => ['maintenance_manager', 'inactive', 403],
        ];
    }

    private function makeOrganization(string $name): Organization
    {
        $organization = new Organization;
        $organization->name = $name;
        $organization->save();

        return $organization;
    }

    private function makePart(Organization $organization): SparePart
    {
        return $organization->spareParts()->create(['code' => 'FILTER', 'name' => 'Filter', 'unit' => 'piece']);
    }

    private function makeStock(Site $site, int $quantity, int $minimum = 0): void
    {
        $site->siteStocks()->create([
            'organization_id' => $this->organization->id,
            'spare_part_id' => $this->part->id,
            'quantity' => $quantity,
            'minimum_stock_level' => $minimum,
        ]);
    }

    private function makeUser(Organization $organization, string $role = 'maintenance_manager', string $status = 'active'): User
    {
        return User::factory()->create(['organization_id' => $organization->id, 'role' => $role, 'status' => $status]);
    }

    private function payload(): array
    {
        return [
            'from_site_id' => $this->source->id,
            'to_site_id' => $this->destination->id,
            'spare_part_id' => $this->part->id,
            'quantity' => 3,
            'idempotency_key' => 'transfer-1',
        ];
    }
}
