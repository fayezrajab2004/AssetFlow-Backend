<?php

namespace Tests\Feature\Sites;

use App\Models\Organization;
use App\Models\Site;
use App\Models\SiteStock;
use App\Models\SparePart;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SiteStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_reports_stock_status_boundaries_and_unrecorded_parts_without_writing(): void
    {
        $organization = $this->makeOrganization('Local');
        $site = $organization->sites()->create(['name' => 'Main']);
        $otherSite = $organization->sites()->create(['name' => 'Other']);
        $this->actingAs($this->makeUser($organization));

        $cases = [
            ['ZERO', 0, 5, 'out_of_stock'],
            ['BELOW', 1, 5, 'low_stock'],
            ['EQUAL', 5, 5, 'low_stock'],
            ['ABOVE', 6, 5, 'in_stock'],
            ['NO-THRESHOLD', 1, 0, 'in_stock'],
        ];

        foreach ($cases as [$code, $quantity, $minimum]) {
            $part = $this->makePart($organization, $code);
            $this->makeStock($site, $part, $quantity, $minimum);
        }

        $unrecorded = $this->makePart($organization, 'UNRECORDED');
        $this->makeStock($otherSite, $unrecorded, 8, 7);

        $response = $this->getJson("/api/sites/{$site->id}/stock")
            ->assertOk()->assertJsonCount(6, 'data');

        foreach ($cases as $index => [$code, $quantity, $minimum, $status]) {
            $response->assertJsonPath("data.{$index}.spare_part.code", $code)
                ->assertJsonPath("data.{$index}.quantity", $quantity)
                ->assertJsonPath("data.{$index}.minimum_stock_level", $minimum)
                ->assertJsonPath("data.{$index}.stock_status", $status);
        }

        $response->assertJsonPath('data.5.id', null)
            ->assertJsonPath('data.5.site_id', $site->id)
            ->assertJsonPath('data.5.spare_part.id', $unrecorded->id)
            ->assertJsonPath('data.5.spare_part.name', 'Part UNRECORDED')
            ->assertJsonPath('data.5.spare_part.unit', 'piece')
            ->assertJsonPath('data.5.quantity', 0)
            ->assertJsonPath('data.5.minimum_stock_level', 0)
            ->assertJsonPath('data.5.stock_status', 'out_of_stock');

        $this->assertDatabaseMissing('site_stocks', ['site_id' => $site->id, 'spare_part_id' => $unrecorded->id]);
        $this->assertDatabaseCount('site_stocks', 6);
    }

    public function test_patch_creates_a_zero_quantity_row_and_updates_only_its_threshold(): void
    {
        $organization = $this->makeOrganization('Local');
        $site = $organization->sites()->create(['name' => 'Main']);
        $part = $this->makePart($organization, 'FILTER');
        $this->actingAs($this->makeUser($organization));
        $url = "/api/sites/{$site->id}/stock/{$part->id}";

        $response = $this->patchJson($url, ['minimum_stock_level' => 4])
            ->assertOk()
            ->assertJsonPath('data.organization_id', $organization->id)
            ->assertJsonPath('data.site_id', $site->id)
            ->assertJsonPath('data.spare_part_id', $part->id)
            ->assertJsonPath('data.spare_part.code', 'FILTER')
            ->assertJsonPath('data.quantity', 0)
            ->assertJsonPath('data.minimum_stock_level', 4)
            ->assertJsonPath('data.stock_status', 'out_of_stock');

        $stock = $organization->siteStocks()->findOrFail($response->json('data.id'));
        $this->assertTrue($stock->organization->is($organization));
        $this->assertTrue($stock->site->is($site));
        $this->assertTrue($stock->sparePart->is($part));
        $stock->update(['quantity' => 5]);

        $this->patchJson($url, ['minimum_stock_level' => 5])
            ->assertOk()->assertJsonPath('data.id', $stock->id)
            ->assertJsonPath('data.quantity', 5)
            ->assertJsonPath('data.minimum_stock_level', 5)
            ->assertJsonPath('data.stock_status', 'low_stock');

        $this->patchJson($url, ['minimum_stock_level' => 0])
            ->assertOk()->assertJsonPath('data.minimum_stock_level', 0)
            ->assertJsonPath('data.stock_status', 'in_stock');
        $this->assertDatabaseHas('site_stocks', ['id' => $stock->id, 'quantity' => 5, 'minimum_stock_level' => 0]);
        $this->assertDatabaseCount('site_stocks', 1);
    }

    public function test_database_disallows_duplicate_stock_for_the_same_site_and_part(): void
    {
        $organization = $this->makeOrganization('Local');
        $site = $organization->sites()->create(['name' => 'Main']);
        $otherSite = $organization->sites()->create(['name' => 'Other']);
        $part = $this->makePart($organization, 'FILTER');

        $this->makeStock($site, $part, 1, 0);
        $this->makeStock($otherSite, $part, 2, 0);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->makeStock($site, $part, 3, 0);
    }

    public function test_patch_rejects_quantity_and_tenant_keys_without_changing_stock(): void
    {
        $organization = $this->makeOrganization('Local');
        $site = $organization->sites()->create(['name' => 'Main']);
        $part = $this->makePart($organization, 'FILTER');
        $unrecorded = $this->makePart($organization, 'UNRECORDED');
        $stock = $this->makeStock($site, $part, 7, 3);
        $this->actingAs($this->makeUser($organization));
        $url = "/api/sites/{$site->id}/stock/{$part->id}";

        foreach ([10, 0, null] as $quantity) {
            $this->patchJson($url, ['quantity' => $quantity, 'minimum_stock_level' => 4])
                ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        }

        $this->patchJson("/api/sites/{$site->id}/stock/{$unrecorded->id}", ['quantity' => 2, 'minimum_stock_level' => 4])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->patchJson($url, [
            'minimum_stock_level' => 4,
            'organization_id' => $organization->id,
            'site_id' => $site->id,
            'spare_part_id' => $part->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['organization_id', 'site_id', 'spare_part_id']);

        $this->assertDatabaseHas('site_stocks', ['id' => $stock->id, 'quantity' => 7, 'minimum_stock_level' => 3]);
        $this->assertDatabaseCount('site_stocks', 1);
    }

    public function test_patch_requires_a_nonnegative_integer_threshold_within_the_column_range(): void
    {
        $organization = $this->makeOrganization('Local');
        $site = $organization->sites()->create(['name' => 'Main']);
        $part = $this->makePart($organization, 'FILTER');
        $this->actingAs($this->makeUser($organization));
        $url = "/api/sites/{$site->id}/stock/{$part->id}";

        $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('minimum_stock_level');

        foreach ([null, -1, 1.5, true, '2', 4294967296] as $invalid) {
            $this->patchJson($url, ['minimum_stock_level' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('minimum_stock_level');
        }

        $this->assertDatabaseCount('site_stocks', 0);
    }

    public function test_only_local_sites_parts_and_stock_rows_are_accessible(): void
    {
        $organization = $this->makeOrganization('Local');
        $foreign = $this->makeOrganization('Foreign');
        $site = $organization->sites()->create(['name' => 'Main']);
        $foreignSite = $foreign->sites()->create(['name' => 'Foreign site']);
        $part = $this->makePart($organization, 'FILTER');
        $foreignPart = $this->makePart($foreign, 'FOREIGN');
        $this->actingAs($this->makeUser($organization));

        $this->makeStock($foreignSite, $foreignPart, 8, 3);
        $this->makeStock($site, $foreignPart, 9, 4);
        $conflicting = SiteStock::create([
            'organization_id' => $foreign->id,
            'site_id' => $site->id,
            'spare_part_id' => $part->id,
            'quantity' => 10,
            'minimum_stock_level' => 5,
        ]);

        $this->getJson("/api/sites/{$site->id}/stock")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.spare_part_id', $part->id)
            ->assertJsonPath('data.0.quantity', 0);
        $this->getJson("/api/sites/{$foreignSite->id}/stock")->assertNotFound();
        $this->getJson('/api/sites/99999/stock')->assertNotFound();
        $this->patchJson("/api/sites/{$foreignSite->id}/stock/{$part->id}", ['minimum_stock_level' => 7])->assertNotFound();
        $this->patchJson("/api/sites/{$site->id}/stock/{$foreignPart->id}", ['minimum_stock_level' => 7])->assertNotFound();
        $this->patchJson("/api/sites/{$site->id}/stock/99999", ['minimum_stock_level' => 7])->assertNotFound();
        $this->patchJson("/api/sites/{$site->id}/stock/{$part->id}", ['minimum_stock_level' => 7])->assertNotFound();
        $this->assertDatabaseHas('site_stocks', ['id' => $conflicting->id, 'quantity' => 10, 'minimum_stock_level' => 5]);
        $this->assertDatabaseCount('site_stocks', 3);
    }

    #[DataProvider('unauthorizedActors')]
    public function test_stock_endpoints_require_an_active_manager(?string $role, string $status, int $expected): void
    {
        $organization = $this->makeOrganization('Local');
        $site = $organization->sites()->create(['name' => 'Main']);
        $part = $this->makePart($organization, 'FILTER');

        if ($role !== null) {
            $this->actingAs($this->makeUser($organization, $role, $status));
        }

        $this->getJson("/api/sites/{$site->id}/stock")->assertStatus($expected);
        $this->patchJson("/api/sites/{$site->id}/stock/{$part->id}", ['minimum_stock_level' => 3])
            ->assertStatus($expected);
        $this->assertDatabaseCount('site_stocks', 0);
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

    private function makeUser(Organization $organization, string $role = 'maintenance_manager', string $status = 'active'): User
    {
        return User::factory()->create([
            'organization_id' => $organization->id,
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function makePart(Organization $organization, string $code): SparePart
    {
        return $organization->spareParts()->create(['code' => $code, 'name' => "Part {$code}", 'unit' => 'piece']);
    }

    private function makeStock(Site $site, SparePart $part, int $quantity, int $minimum): SiteStock
    {
        return $site->siteStocks()->create([
            'organization_id' => $site->organization_id,
            'spare_part_id' => $part->id,
            'quantity' => $quantity,
            'minimum_stock_level' => $minimum,
        ]);
    }
}
