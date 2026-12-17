<?php

namespace Tests\Feature\SpareParts;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SparePartCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_create_and_view_a_part_with_default_values(): void
    {
        $organization = $this->makeOrganization('Local');
        $this->actingAs($this->makeUser($organization));

        $response = $this->postJson('/api/spare-parts', $this->partData())
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $organization->id)
            ->assertJsonPath('data.code', 'FILTER-01')
            ->assertJsonPath('data.name', 'Oil filter')
            ->assertJsonPath('data.unit', 'piece')
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.reference_unit_cost', null)
            ->assertJsonPath('data.is_active', true);

        $part = $organization->spareParts()->findOrFail($response->json('data.id'));
        $this->assertTrue($part->organization->is($organization));

        $this->getJson("/api/spare-parts/{$part->id}")
            ->assertOk()
            ->assertJsonPath('data', $response->json('data'));
        $this->getJson('/api/spare-parts')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_manager_can_update_and_deactivate_a_part_without_deleting_it(): void
    {
        $organization = $this->makeOrganization('Local');
        $this->actingAs($this->makeUser($organization));
        $part = $organization->spareParts()->create($this->partData() + [
            'description' => 'OEM part',
            'reference_unit_cost' => '10.50',
        ]);
        $url = "/api/spare-parts/{$part->id}";

        $this->patchJson($url, [
            'code' => 'FILTER-02',
            'name' => 'Replacement filter',
            'reference_unit_cost' => 0,
            'description' => null,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.code', 'FILTER-02')
            ->assertJsonPath('data.name', 'Replacement filter')
            ->assertJsonPath('data.unit', 'piece')
            ->assertJsonPath('data.reference_unit_cost', '0.00')
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.is_active', false);

        $this->patchJson($url, ['reference_unit_cost' => null])
            ->assertOk()->assertJsonPath('data.reference_unit_cost', null);
        $this->deleteJson($url)->assertMethodNotAllowed();
        $this->assertFalse($part->fresh()->is_active);
        $this->getJson('/api/spare-parts')->assertOk()->assertJsonPath('data.0.is_active', false);
    }

    public function test_search_matches_code_or_name_only_within_the_managers_organization(): void
    {
        $organization = $this->makeOrganization('Local');
        $foreign = $this->makeOrganization('Foreign');
        $this->actingAs($this->makeUser($organization));
        $byCode = $organization->spareParts()->create(['code' => 'FILTER_10', 'name' => 'Cartridge'] + $this->partData());
        $byName = $organization->spareParts()->create(['code' => 'PN-10', 'name' => 'Air Filter'] + $this->partData());
        $organization->spareParts()->create(['code' => 'BELT-10', 'name' => 'Drive belt'] + $this->partData());
        $foreign->spareParts()->create(['code' => 'PN-20', 'name' => 'Fuel filter'] + $this->partData());

        $this->getJson('/api/spare-parts')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/spare-parts?search=filter')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $byName->id)
            ->assertJsonPath('data.1.id', $byCode->id);
        $this->getJson('/api/spare-parts?search=missing')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/spare-parts?search=_10')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $byCode->id);
        $this->getJson('/api/spare-parts?search[]=filter')
            ->assertUnprocessable()->assertJsonValidationErrors('search');
    }

    public function test_code_is_unique_per_organization_on_create_and_update(): void
    {
        $organization = $this->makeOrganization('Local');
        $foreign = $this->makeOrganization('Foreign');
        $this->actingAs($this->makeUser($organization));
        $foreign->spareParts()->create($this->partData());

        $response = $this->postJson('/api/spare-parts', $this->partData() + ['reference_unit_cost' => '12.30'])
            ->assertCreated()->assertJsonPath('data.reference_unit_cost', '12.30');
        $url = '/api/spare-parts/'.$response->json('data.id');
        $other = $organization->spareParts()->create(['code' => 'OTHER'] + $this->partData());
        $foreign->spareParts()->create(['code' => 'FOREIGN-ONLY'] + $this->partData());

        $this->postJson('/api/spare-parts', $this->partData())
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson($url, ['code' => $other->code])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson($url, ['code' => 'FILTER-01'])->assertOk();
        $this->patchJson($url, ['code' => 'FOREIGN-ONLY'])->assertOk();
    }

    public function test_database_rejects_duplicate_codes_within_one_organization(): void
    {
        $organization = $this->makeOrganization('Local');
        $organization->spareParts()->create($this->partData());

        $this->expectException(UniqueConstraintViolationException::class);

        $organization->spareParts()->create($this->partData());
    }

    public function test_validation_rejects_missing_fields_invalid_values_and_tenant_overrides(): void
    {
        $organization = $this->makeOrganization('Local');
        $foreign = $this->makeOrganization('Foreign');
        $this->actingAs($this->makeUser($organization));
        $part = $organization->spareParts()->create($this->partData());
        $url = "/api/spare-parts/{$part->id}";

        $this->postJson('/api/spare-parts', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'name', 'unit']);

        $invalid = [
            'code' => str_repeat('X', 101),
            'name' => 11,
            'unit' => str_repeat('X', 51),
            'description' => [],
            'reference_unit_cost' => -0.01,
            'is_active' => null,
            'organization_id' => $foreign->id,
        ];

        $this->postJson('/api/spare-parts', $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors(array_keys($invalid));
        $this->patchJson($url, $invalid)
            ->assertUnprocessable()->assertJsonValidationErrors(array_keys($invalid));

        foreach (['0.001', '10000000000.00', 'not a cost'] as $cost) {
            $this->patchJson($url, ['reference_unit_cost' => $cost])
                ->assertUnprocessable()->assertJsonValidationErrors('reference_unit_cost');
        }

        $this->patchJson($url, ['organization_id' => null, 'unit' => 'box'])
            ->assertOk()->assertJsonPath('data.organization_id', $organization->id);
        $this->assertDatabaseCount('spare_parts', 1);
        $this->assertDatabaseHas('spare_parts', ['id' => $part->id, 'organization_id' => $organization->id, 'unit' => 'box']);
    }

    public function test_manager_cannot_view_or_patch_a_foreign_part(): void
    {
        $organization = $this->makeOrganization('Local');
        $foreign = $this->makeOrganization('Foreign');
        $part = $foreign->spareParts()->create($this->partData());
        $this->actingAs($this->makeUser($organization));
        $url = "/api/spare-parts/{$part->id}";

        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, ['name' => 'Changed'])->assertNotFound();
        $this->patchJson($url, ['name' => null])->assertNotFound();
        $this->assertSame('Oil filter', $part->fresh()->name);
    }

    #[DataProvider('unauthorizedActors')]
    public function test_catalog_endpoints_require_an_active_manager(?string $role, string $status, int $expected): void
    {
        $organization = $this->makeOrganization('Local');
        $part = $organization->spareParts()->create($this->partData());

        if ($role !== null) {
            $this->actingAs($this->makeUser($organization, $role, $status));
        }

        $this->getJson('/api/spare-parts')->assertStatus($expected);
        $this->postJson('/api/spare-parts', $this->partData())->assertStatus($expected);
        $this->getJson("/api/spare-parts/{$part->id}")->assertStatus($expected);
        $this->patchJson("/api/spare-parts/{$part->id}", ['is_active' => false])->assertStatus($expected);
        $this->assertDatabaseCount('spare_parts', 1);
        $this->assertTrue($part->fresh()->is_active);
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

    private function partData(): array
    {
        return ['code' => 'FILTER-01', 'name' => 'Oil filter', 'unit' => 'piece'];
    }
}
