<?php

namespace Tests\Feature\WorkOrders;

use App\Enums\StockOperationType;
use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\SparePart;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\InventoryService;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class WorkOrderInventoryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Site $site;

    private SparePart $part;

    private User $technician;

    private WorkOrder $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = $this->makeOrganization('Local');
        $this->site = $this->organization->sites()->create(['name' => 'Main']);
        $this->part = $this->makePart($this->organization);
        $this->technician = $this->makeUser($this->organization, 'technician');
        $this->order = $this->makeOrder($this->organization, $this->site, $this->technician);
        $this->site->siteStocks()->create([
            'organization_id' => $this->organization->id,
            'spare_part_id' => $this->part->id,
            'quantity' => 8,
            'minimum_stock_level' => 2,
        ]);
    }

    public function test_assigned_technician_can_deduct_stock_and_record_one_movement(): void
    {
        $result = $this->deduct();
        $movement = $result['movement'];

        $this->assertFalse($result['replayed']);
        $this->assertSame(StockOperationType::WorkOrderConsumption, $movement->operation->type);
        $this->assertSame($this->technician->id, $movement->operation->actor_id);
        $this->assertSame($this->organization->id, $movement->organization_id);
        $this->assertSame($this->site->id, $movement->site_id);
        $this->assertSame($this->part->id, $movement->spare_part_id);
        $this->assertSame(-3, $movement->quantity_change);
        $this->assertSame(8, $movement->quantity_before);
        $this->assertSame(5, $movement->quantity_after);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 5, 'minimum_stock_level' => 2]);
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_an_insufficient_deduction_rolls_back_even_if_the_caller_catches_the_error(): void
    {
        DB::transaction(function (): void {
            $order = WorkOrder::lockForUpdate()->findOrFail($this->order->id);

            try {
                app(InventoryService::class)->deductForWorkOrder($this->technician, $order, $this->site->id, $this->part->id, 9, 'parts-1');
                $this->fail('The deduction should have been rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('quantity', $exception->errors());
            }

            $this->assertDatabaseCount('stock_operations', 0);
            $this->assertDatabaseCount('stock_movements', 0);
        });

        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 8]);
        $this->assertFalse($this->deduct()['replayed']);
    }

    public function test_quantity_must_be_positive(): void
    {
        $this->expectException(ValidationException::class);

        $this->deduct(quantity: 0);
    }

    public function test_foreign_work_orders_sites_and_parts_are_rejected(): void
    {
        $foreign = $this->makeOrganization('Foreign');
        $foreignSite = $foreign->sites()->create(['name' => 'Foreign site']);
        $foreignPart = $this->makePart($foreign);
        $foreignTechnician = $this->makeUser($foreign, 'technician');
        $foreignOrder = $this->makeOrder($foreign, $foreignSite, $foreignTechnician);

        $this->assertHttpFailure(404, fn () => $this->deduct(order: $foreignOrder));
        $this->assertHttpFailure(404, fn () => $this->deduct(actor: $foreignTechnician));
        $foreignReferences = [
            Site::class => fn () => $this->deduct(site: $foreignSite),
            SparePart::class => fn () => $this->deduct(part: $foreignPart),
        ];
        foreach ($foreignReferences as $model => $deduct) {
            try {
                $deduct();
                $this->fail("The foreign {$model} should have been rejected.");
            } catch (ModelNotFoundException $exception) {
                $this->assertSame($model, $exception->getModel());
            }
        }

        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 8]);
    }

    public function test_other_technicians_cannot_deduct_or_replay(): void
    {
        $otherTechnician = $this->makeUser($this->organization, 'technician');
        $this->assertHttpFailure(403, fn () => $this->deduct(actor: $otherTechnician));
        $this->assertDatabaseCount('stock_operations', 0);

        $this->deduct();

        $this->assertHttpFailure(403, fn () => $this->deduct(actor: $otherTechnician));
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    #[DataProvider('ineligibleStatuses')]
    public function test_new_deductions_require_an_order_in_progress(string $status): void
    {
        $this->order->update(['status' => $status]);

        $this->assertHttpFailure(409, fn () => $this->deduct());
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 8]);
    }

    public static function ineligibleStatuses(): array
    {
        return [
            'open' => ['open'],
            'completed' => ['completed'],
        ];
    }

    public function test_a_loaded_external_maintenance_type_blocks_new_deductions(): void
    {
        $this->assertHttpFailure(409, fn () => DB::transaction(function (): void {
            $order = WorkOrder::lockForUpdate()->findOrFail($this->order->id);
            // Simulate the loaded value from Amir's planned schema without persisting it.
            $order->setAttribute('maintenance_type', 'external')->syncOriginalAttribute('maintenance_type');

            app(InventoryService::class)->deductForWorkOrder($this->technician, $order, $this->site->id, $this->part->id, 3, 'parts-1');
        }));

        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 8]);
    }

    public function test_replay_returns_the_original_movement_and_changes_to_the_payload_conflict(): void
    {
        $original = $this->deduct();
        $replay = $this->deduct();

        $this->assertTrue($replay['replayed']);
        $this->assertTrue($replay['movement']->is($original['movement']));
        $this->assertHttpFailure(409, fn () => $this->deduct(quantity: 2));
        $this->assertHttpFailure(409, fn () => $this->deduct(part: $this->makePart($this->organization, 'BELT')));
        $this->assertHttpFailure(409, fn () => $this->deduct(order: $this->makeOrder($this->organization, $this->site, $this->technician)));
        $this->assertHttpFailure(409, fn () => app(InventoryService::class)->recordMovement(
            $this->makeUser($this->organization, 'maintenance_manager'),
            $this->site->id,
            $this->part->id,
            StockOperationType::StockOut,
            3,
            'parts-1',
        ));
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 5]);
    }

    public function test_replay_after_completion_and_a_site_change_uses_the_original_movement(): void
    {
        $original = $this->deduct();
        $newSite = $this->organization->sites()->create(['name' => 'New site']);
        $this->order->issue->asset->update(['site_id' => $newSite->id]);
        $this->order->update(['status' => 'completed', 'completed_at' => now()]);

        $replay = $this->deduct(site: $newSite);

        $this->assertTrue($replay['replayed']);
        $this->assertTrue($replay['movement']->is($original['movement']));
        $this->assertSame($this->site->id, $replay['movement']->site_id);
        $this->assertDatabaseCount('site_stocks', 1);
        $this->assertDatabaseCount('stock_operations', 1);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_separate_confirmations_can_deduct_the_same_part(): void
    {
        $first = $this->deduct();
        $second = $this->deduct(key: 'parts-2');

        $this->assertFalse($second['replayed']);
        $this->assertNotSame($first['movement']->stock_operation_id, $second['movement']->stock_operation_id);
        $this->assertSame(5, $second['movement']->quantity_before);
        $this->assertSame(2, $second['movement']->quantity_after);
        $this->assertDatabaseCount('stock_operations', 2);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_failure_in_the_callers_transaction_rolls_back_the_deduction_and_allows_retry(): void
    {
        $failure = new RuntimeException('Caller failed after the deduction.');

        try {
            DB::transaction(function () use ($failure): never {
                $order = WorkOrder::lockForUpdate()->findOrFail($this->order->id);
                $transactionLevel = DB::transactionLevel();
                $result = app(InventoryService::class)->deductForWorkOrder($this->technician, $order, $this->site->id, $this->part->id, 3, 'parts-1');

                $this->assertFalse($result['replayed']);
                $this->assertSame($transactionLevel, DB::transactionLevel());
                $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 5]);

                throw $failure;
            });
            $this->fail('The caller transaction should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertDatabaseHas('site_stocks', ['site_id' => $this->site->id, 'quantity' => 8]);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertFalse($this->deduct()['replayed']);
    }

    private function deduct(
        int $quantity = 3,
        string $key = 'parts-1',
        ?User $actor = null,
        ?WorkOrder $order = null,
        ?Site $site = null,
        ?SparePart $part = null,
    ): array {
        return DB::transaction(fn () => app(InventoryService::class)->deductForWorkOrder(
            $actor ?? $this->technician,
            WorkOrder::lockForUpdate()->findOrFail(($order ?? $this->order)->id),
            ($site ?? $this->site)->id,
            ($part ?? $this->part)->id,
            $quantity,
            $key,
        ));
    }

    private function assertHttpFailure(int $status, Closure $action): void
    {
        try {
            $action();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function makeOrganization(string $name): Organization
    {
        $organization = new Organization;
        $organization->name = $name;
        $organization->save();

        return $organization;
    }

    private function makeUser(Organization $organization, string $role): User
    {
        return User::factory()->create(['organization_id' => $organization->id, 'role' => $role, 'status' => 'active']);
    }

    private function makePart(Organization $organization, string $code = 'FILTER'): SparePart
    {
        return $organization->spareParts()->create(['code' => $code, 'name' => 'Spare part', 'unit' => 'piece']);
    }

    private function makeOrder(Organization $organization, Site $site, User $technician): WorkOrder
    {
        $manager = $this->makeUser($organization, 'maintenance_manager');
        $asset = Asset::forceCreate([
            'organization_id' => $organization->id,
            'site_id' => $site->id,
            'code' => 'ASSET-'.($organization->workOrders()->count() + 1),
            'name' => 'Asset',
            'type' => 'Machine',
        ]);
        $issue = Issue::factory()->forReporter($this->makeUser($organization, 'reporter'), $asset)->create();

        return $organization->workOrders()->create([
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);
    }
}
