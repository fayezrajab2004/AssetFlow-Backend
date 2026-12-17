<?php

namespace Tests\Feature\Sites;

use App\Models\Organization;
use App\Models\Site;
use App\Models\SiteStock;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StockMovementTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Site $site;

    private SparePart $part;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->makeOrganization('Local');
        $this->site = $this->organization->sites()->create(['name' => 'Main']);
        $this->part = $this->makePart($this->organization, 'FILTER');
    }

    public function test_stock_in_creates_a_missing_balance_and_stock_out_keeps_a_signed_ledger(): void
    {
        $manager = $this->makeUser($this->organization);
        $this->actingAs($manager);
        $url = $this->movementsUrl();

        $receipt = $this->postJson($url, $this->payload('receive-1', 'stock_in', 8))
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $this->organization->id)
            ->assertJsonPath('data.actor_id', $manager->id)
            ->assertJsonPath('data.site_id', $this->site->id)
            ->assertJsonPath('data.spare_part_id', $this->part->id)
            ->assertJsonPath('data.type', 'stock_in')
            ->assertJsonPath('data.quantity_change', 8)
            ->assertJsonPath('data.quantity_before', 0)
            ->assertJsonPath('data.quantity_after', 8);

        $this->assertDatabaseHas('site_stocks', [
            'site_id' => $this->site->id, 'spare_part_id' => $this->part->id,
            'quantity' => 8, 'minimum_stock_level' => 0,
        ]);
        $operation = $this->organization->stockOperations()->findOrFail($receipt->json('data.stock_operation_id'));
        $this->assertTrue($operation->actor->is($manager));
        $this->assertSame('receive-1', $operation->idempotency_key);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $operation->request_fingerprint);

        $this->patchJson("/api/sites/{$this->site->id}/stock/{$this->part->id}", ['minimum_stock_level' => 2])->assertOk();
        $this->postJson($url, $this->payload('issue-1', 'stock_out', 8))
            ->assertCreated()
            ->assertJsonPath('data.type', 'stock_out')
            ->assertJsonPath('data.quantity_change', -8)
            ->assertJsonPath('data.quantity_before', 8)
            ->assertJsonPath('data.quantity_after', 0);

        $this->getJson("/api/sites/{$this->site->id}/stock")->assertOk()
            ->assertJsonPath('data.0.quantity', 0)
            ->assertJsonPath('data.0.minimum_stock_level', 2);
        $this->assertDatabaseCount('site_stocks', 1);
        $this->assertDatabaseCount('stock_operations', 2);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_history_is_newest_first_and_cursor_paginated_for_the_selected_site(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $url = $this->movementsUrl();
        $otherSite = $this->organization->sites()->create(['name' => 'Other']);

        $first = $this->postJson($url, $this->payload('first'))->assertCreated()->json('data');
        $this->postJson($this->movementsUrl($otherSite), $this->payload('other'))->assertCreated();
        $last = $this->postJson($url, $this->payload('last', 'stock_out', 1))->assertCreated()->json('data');

        $page = $this->getJson($url.'?per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', $last);
        $this->assertNotNull($page->json('links.next'));
        $this->getJson($page->json('links.next'))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', $first)->assertJsonPath('links.next', null);
    }

    public function test_it_rejects_negative_and_overflowing_balances_without_recording_operations(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $url = $this->movementsUrl();
        $this->postJson($url, $this->payload('empty', 'stock_out', 1))
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('site_stocks', 0);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);

        $this->postJson($url, $this->payload('fill', 'stock_in', SiteStock::MAX_QUANTITY))
            ->assertCreated()->assertJsonPath('data.quantity_after', SiteStock::MAX_QUANTITY);
        $this->postJson($url, $this->payload('overflow'))
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => SiteStock::MAX_QUANTITY]);
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_replay_returns_the_original_movement_after_the_balance_changes(): void
    {
        $manager = $this->makeUser($this->organization);
        $this->actingAs($manager);
        $url = $this->movementsUrl();
        $payload = $this->payload('retry', 'stock_in', 6);
        $original = $this->postJson($url, $payload)->assertCreated()->json('data');
        $this->postJson($url, $this->payload('change', 'stock_out', 4))->assertCreated();

        $this->actingAs($this->makeUser($this->organization));
        $this->postJson($url, array_reverse($payload, true))->assertCreated()
            ->assertJsonPath('data', $original);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 2]);
        $this->assertDatabaseCount('stock_operations', 2);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_a_key_cannot_be_reused_with_a_different_quantity_type_part_or_site(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $otherSite = $this->organization->sites()->create(['name' => 'Other']);
        $otherPart = $this->makePart($this->organization, 'BELT');
        $url = $this->movementsUrl();
        $payload = $this->payload('same-key', 'stock_in', 3);
        $this->postJson($url, $payload)->assertCreated();

        foreach ([['quantity' => 1], ['type' => 'stock_out'], ['spare_part_id' => $otherPart->id]] as $change) {
            $this->postJson($url, $change + $payload)->assertConflict();
        }

        $this->postJson($this->movementsUrl($otherSite), $payload)->assertConflict();
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 3]);
        $this->assertDatabaseCount('site_stocks', 1);
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_idempotency_keys_are_unique_in_the_database_per_organization(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $this->postJson($this->movementsUrl(), $this->payload('db-key'))->assertCreated();
        $operation = $this->organization->stockOperations()->firstOrFail();

        $this->expectException(UniqueConstraintViolationException::class);

        StockOperation::create($operation->getAttributes());
    }

    public function test_managers_cannot_read_or_write_foreign_stock_and_can_reuse_keys_across_organizations(): void
    {
        $foreign = $this->makeOrganization('Foreign');
        $foreignSite = $foreign->sites()->create(['name' => 'Foreign site']);
        $foreignPart = $this->makePart($foreign, 'FOREIGN');
        $foreignUrl = $this->movementsUrl($foreignSite);
        $url = $this->movementsUrl();

        $this->actingAs($this->makeUser($foreign));
        $this->postJson($foreignUrl, ['spare_part_id' => $foreignPart->id] + $this->payload('shared', 'stock_in', 3))
            ->assertCreated();

        $this->actingAs($this->makeUser($this->organization));
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($foreignUrl)->assertNotFound();
        $this->postJson($foreignUrl, $this->payload('foreign-site'))->assertNotFound();
        $this->postJson($url, ['spare_part_id' => $foreignPart->id] + $this->payload('foreign-part'))->assertNotFound();
        $this->postJson($url, $this->payload('shared', 'stock_in', 4))->assertCreated();

        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.quantity_after', 4);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $foreignSite->id, 'quantity' => 3]);
        $this->assertDatabaseCount('stock_operations', 2);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_a_failure_after_inserting_the_movement_rolls_back_the_entire_operation(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $payload = $this->payload('rollback');
        $event = 'eloquent.created: '.StockMovement::class;
        Event::listen($event, function (): never {
            throw new RuntimeException('Simulated failure after the movement insert');
        });

        $this->withoutExceptionHandling();
        try {
            $this->postJson($this->movementsUrl(), $payload);
            $this->fail('The stock movement should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure after the movement insert', $exception->getMessage());
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseCount('site_stocks', 0);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->postJson($this->movementsUrl(), $payload)->assertCreated()
            ->assertJsonPath('data.quantity_before', 0)->assertJsonPath('data.quantity_after', 2);
    }

    public function test_stock_movement_input_is_validated(): void
    {
        $this->actingAs($this->makeUser($this->organization));
        $url = $this->movementsUrl();
        $fields = ['spare_part_id', 'type', 'quantity', 'idempotency_key'];

        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors($fields);
        $this->postJson($url, [
            'spare_part_id' => 0,
            'type' => 'transfer',
            'quantity' => 0,
            'idempotency_key' => str_repeat('x', 129),
        ])->assertUnprocessable()->assertJsonValidationErrors($fields);
        $this->assertDatabaseCount('stock_operations', 0);
    }

    #[DataProvider('unauthorizedActors')]
    public function test_stock_movement_endpoints_require_an_active_manager(?string $role, string $status, int $expected): void
    {
        if ($role !== null) {
            $this->actingAs($this->makeUser($this->organization, $role, $status));
        }

        $this->getJson($this->movementsUrl())->assertStatus($expected);
        $this->postJson($this->movementsUrl(), $this->payload('unauthorized'))->assertStatus($expected);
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

    private function makePart(Organization $organization, string $code): SparePart
    {
        return $organization->spareParts()->create(['code' => $code, 'name' => 'Test part', 'unit' => 'piece']);
    }

    private function makeUser(Organization $organization, string $role = 'maintenance_manager', string $status = 'active'): User
    {
        return User::factory()->create(['organization_id' => $organization->id, 'role' => $role, 'status' => $status]);
    }

    private function movementsUrl(?Site $site = null): string
    {
        return '/api/sites/'.($site ?? $this->site)->id.'/stock-movements';
    }

    private function payload(string $key, string $type = 'stock_in', int $quantity = 2): array
    {
        return [
            'spare_part_id' => $this->part->id,
            'type' => $type,
            'quantity' => $quantity,
            'idempotency_key' => $key,
        ];
    }
}
