<?php

namespace Tests\Feature\Inventory;

use App\Models\Organization;
use App\Models\Site;
use App\Models\SparePart;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryRouteIdTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Site $site;

    private SparePart $part;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = new Organization;
        $this->organization->name = 'Inventory';
        $this->organization->save();
        $this->site = $this->organization->sites()->create(['name' => 'Main']);
        $this->part = $this->organization->spareParts()->create(['code' => 'FILTER', 'name' => 'Filter', 'unit' => 'piece']);

        $this->actingAs(User::factory()->create([
            'organization_id' => $this->organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]));
    }

    #[DataProvider('inventoryRoutes')]
    public function test_oversized_route_ids_return_not_found(string $method, string $path, array $payload = []): void
    {
        $url = '/api/'.strtr($path, [
            '{oversized}' => str_repeat('9', strlen((string) PHP_INT_MAX)),
            '{site}' => $this->site->id,
            '{part}' => $this->part->id,
        ]);

        if ($method === 'POST') {
            $payload['spare_part_id'] = $this->part->id;
        }

        $this->json($method, $url, $payload)->assertNotFound();
        $this->assertDatabaseHas('spare_parts', ['id' => $this->part->id, 'name' => 'Filter']);
        $this->assertDatabaseCount('site_stocks', 0);
        $this->assertDatabaseCount('stock_operations', 0);
    }

    public static function inventoryRoutes(): array
    {
        return [
            'show spare part' => ['GET', 'spare-parts/{oversized}'],
            'update spare part' => ['PATCH', 'spare-parts/{oversized}', ['name' => 'Renamed filter']],
            'list site stock' => ['GET', 'sites/{oversized}/stock'],
            'update stock with oversized site ID' => ['PATCH', 'sites/{oversized}/stock/{part}', ['minimum_stock_level' => 1]],
            'update stock with oversized part ID' => ['PATCH', 'sites/{site}/stock/{oversized}', ['minimum_stock_level' => 1]],
            'list stock movements' => ['GET', 'sites/{oversized}/stock-movements'],
            'create stock movement' => ['POST', 'sites/{oversized}/stock-movements', [
                'type' => 'stock_in', 'quantity' => 1, 'idempotency_key' => 'route-id-boundary',
            ]],
        ];
    }

    public function test_maximum_integer_id_with_leading_zeros_remains_valid(): void
    {
        $part = $this->organization->spareParts()->make(['code' => 'MAX', 'name' => 'Maximum ID', 'unit' => 'piece']);
        $part->id = PHP_INT_MAX;
        $part->save();

        $this->getJson('/api/spare-parts/000'.PHP_INT_MAX)
            ->assertOk()->assertJsonPath('data.id', PHP_INT_MAX);
    }
}
