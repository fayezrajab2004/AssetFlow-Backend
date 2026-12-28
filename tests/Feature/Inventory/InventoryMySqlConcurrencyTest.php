<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockOperationType;
use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\SiteStock;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\InventoryService;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedMariaDb;
use Tests\TestCase;

class InventoryMySqlConcurrencyTest extends TestCase
{
    private Connection $connection;

    private ?Organization $organization = null;

    private User $actor;

    private Site $source;

    private Site $destination;

    private SparePart $part;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ASSETFLOW_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Set ASSETFLOW_MYSQL_CONCURRENCY=1 to run against the isolated MariaDB instance.');
        }

        $this->connection = IsolatedMariaDb::connection($this->app);
        $this->connection->statement('set session innodb_lock_wait_timeout = 15');
        $engines = $this->connection->table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', 'assetflow_test')
            ->whereIn('TABLE_NAME', ['site_stocks', 'stock_operations', 'stock_movements', 'work_orders', 'work_order_parts'])
            ->pluck('ENGINE')->all();
        $this->assertSame(array_fill(0, 5, 'InnoDB'), $engines);

        // These fixtures must be committed so both database sessions can see them.
        $this->organization = new Organization;
        $this->organization->name = 'Inventory concurrency '.bin2hex(random_bytes(8));
        $this->organization->save();
        $this->actor = User::factory()->create([
            'organization_id' => $this->organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
        $this->destination = $this->organization->sites()->create(['name' => 'Destination']);
        $this->source = $this->organization->sites()->create(['name' => 'Source']);
        $this->part = $this->organization->spareParts()->create(['code' => 'FILTER', 'name' => 'Filter', 'unit' => 'piece']);

        foreach ([[$this->source, 5], [$this->destination, 2]] as [$site, $quantity]) {
            $site->siteStocks()->create([
                'organization_id' => $this->organization->id,
                'spare_part_id' => $this->part->id,
                'quantity' => $quantity,
            ]);
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->organization?->exists) {
                $this->connection->transaction(function (): void {
                    foreach (['work_order_parts', 'work_orders', 'issues', 'assets', 'stock_movements', 'stock_operations', 'site_stocks', 'spare_parts', 'sites', 'users'] as $table) {
                        $this->connection->table($table)->where('organization_id', $this->organization->id)->delete();
                    }
                    $this->organization->delete();
                });
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_concurrent_requests_with_the_same_key_replay_one_deduction(): void
    {
        [$first, $second] = $this->contend(
            fn () => $this->stockOut('same-key'),
            'stock_out',
            'same-key',
            'stock_operations',
        );

        $this->assertSame(['status' => 'success', 'id' => $first->id, 'attempts' => 1], $second);
        $this->assertInventory(1, 2, 'same-key', StockOperationType::StockOut, [
            [$this->source->id, -4, 5, 1],
        ]);
    }

    public function test_concurrent_deductions_cannot_overdraw_the_same_stock(): void
    {
        [, $second] = $this->contend(
            fn () => $this->stockOut('first-deduction'),
            'stock_out',
            'second-deduction',
            'site_stocks',
        );

        $this->assertInsufficientStock($second);
        $this->assertInventory(1, 2, 'first-deduction', StockOperationType::StockOut, [
            [$this->source->id, -4, 5, 1],
        ]);
    }

    #[DataProvider('firstOperations')]
    public function test_stock_out_and_transfer_compete_for_the_same_source(StockOperationType $firstOperation): void
    {
        $transferFirst = $firstOperation === StockOperationType::Transfer;
        [, $second] = $this->contend(
            $transferFirst ? fn () => $this->transfer('first') : fn () => $this->stockOut('first'),
            $transferFirst ? 'stock_out' : 'transfer',
            'second',
            'site_stocks',
        );

        $this->assertInsufficientStock($second);
        $movements = [[$this->source->id, -4, 5, 1]];
        if ($transferFirst) {
            $movements[] = [$this->destination->id, 4, 2, 6];
        }
        $this->assertInventory(1, $transferFirst ? 6 : 2, 'first', $firstOperation, $movements);
    }

    public static function firstOperations(): array
    {
        return [
            'stock out holds source first' => [StockOperationType::StockOut],
            'transfer holds source first' => [StockOperationType::Transfer],
        ];
    }

    public function test_concurrent_work_order_consumption_with_the_same_key_replays_once(): void
    {
        $order = $this->workOrder();
        [$first, $second] = $this->contend(
            fn () => $this->consume($order, 'same-key'),
            'consume', 'same-key', 'work_orders', $order,
        );

        $first->assertCreated()->assertJsonPath('replayed', false);
        $this->assertSame(['http' => 200, 'id' => $first->json('data.id'), 'replayed' => true, 'errors' => null, 'attempts' => 1], $second);
        $this->assertConsumption($order, 'same-key');
    }

    public function test_work_orders_competing_for_insufficient_stock_leave_only_the_winning_consumption(): void
    {
        $firstOrder = $this->workOrder();
        $secondOrder = $this->workOrder();
        [$first, $second] = $this->contend(
            fn () => $this->consume($firstOrder, 'first'),
            'consume', 'second', 'spare_parts', $secondOrder,
        );

        $first->assertCreated();
        $this->assertSame(422, $second['http']);
        $this->assertSame(['quantity' => ['Insufficient stock at this site.']], $second['errors']);
        $this->assertSame(1, $second['attempts']);
        $this->assertConsumption($firstOrder, 'first');
    }

    #[DataProvider('inventoryContenders')]
    public function test_consumption_competes_with_inventory_operations(bool $transfer, bool $consumeFirst): void
    {
        $order = $this->workOrder();
        $inventoryOperation = $transfer ? 'transfer' : 'stock_out';

        if ($consumeFirst) {
            [$first, $second] = $this->contend(
                fn () => $this->consume($order, 'first'),
                $inventoryOperation, 'second', 'site_stocks|spare_parts',
            );
            $first->assertCreated();
            $this->assertInsufficientStock($second);
            $this->assertConsumption($order, 'first');

            return;
        }

        [, $second] = $this->contend(
            $transfer ? fn () => $this->transfer('first') : fn () => $this->stockOut('first'),
            'consume', 'second', 'spare_parts|site_stocks', $order, 'eloquent.updated: '.SiteStock::class,
        );

        $this->assertSame(422, $second['http']);
        $this->assertSame(['quantity' => ['Insufficient stock at this site.']], $second['errors']);
        $this->assertSame(1, $second['attempts']);
        $this->assertDatabaseCount('work_order_parts', 0);
        $movements = [[$this->source->id, -4, 5, 1]];
        if ($transfer) {
            $movements[] = [$this->destination->id, 4, 2, 6];
        }
        $this->assertInventory(1, $transfer ? 6 : 2, 'first', $transfer ? StockOperationType::Transfer : StockOperationType::StockOut, $movements);
    }

    public static function inventoryContenders(): array
    {
        return [
            'consumption before stock-out' => [false, true],
            'stock-out before consumption' => [false, false],
            'consumption before transfer' => [true, true],
            'transfer before consumption' => [true, false],
        ];
    }

    public function test_completion_waits_for_consumption_to_commit(): void
    {
        $order = $this->workOrder();
        [$first, $second] = $this->contend(
            fn () => $this->consume($order, 'first'),
            'complete', 'unused', 'work_orders', $order,
        );

        $first->assertCreated();
        $this->assertSame(200, $second['http']);
        $this->assertSame(1, $second['attempts']);
        $this->assertSame('completed', $order->refresh()->status);
        $this->assertConsumption($order, 'first');
    }

    public function test_consumption_waits_for_completion_and_does_not_deduct(): void
    {
        $order = $this->workOrder();
        [$first, $second] = $this->contend(
            fn () => $this->actingAs($order->technician, 'web')->patchJson("/api/work-orders/{$order->id}/status", ['status' => 'completed']),
            'consume', 'second', 'work_orders', $order, 'eloquent.updated: '.WorkOrder::class,
        );

        $first->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame(409, $second['http']);
        $this->assertSame(1, $second['attempts']);
        $this->assertDatabaseCount('work_order_parts', 0);
        $this->assertDatabaseCount('stock_operations', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame([
            $this->destination->id => 2,
            $this->source->id => 5,
        ], $this->organization->siteStocks()->orderBy('site_id')->pluck('quantity', 'site_id')->all());
    }

    private function workOrder(): WorkOrder
    {
        $asset = new Asset(['name' => 'Repair asset', 'code' => 'ASSET-'.bin2hex(random_bytes(4)), 'type' => 'Machine', 'status' => 'operational']);
        $asset->organization_id = $this->organization->id;
        $asset->site()->associate($this->source);
        $asset->save();
        $issue = Issue::factory()->forReporter($this->actor, $asset)->create();
        $technician = User::factory()->create([
            'organization_id' => $this->organization->id,
            'role' => 'technician',
            'status' => 'active',
        ]);

        return WorkOrder::create([
            'organization_id' => $this->organization->id,
            'issue_id' => $issue->id,
            'created_by' => $this->actor->id,
            'assigned_to' => $technician->id,
            'status' => 'in_progress',
            'diagnosis' => 'Worn filter',
            'repair_notes' => 'Replaced filter',
        ]);
    }

    private function consume(WorkOrder $order, string $key): TestResponse
    {
        return $this->actingAs($order->technician, 'web')->postJson("/api/work-orders/{$order->id}/parts-consumption", [
            'spare_part_id' => $this->part->id,
            'quantity' => 4,
            'idempotency_key' => $key,
        ]);
    }

    private function assertConsumption(WorkOrder $order, string $key): void
    {
        $this->assertInventory(1, 2, $key, StockOperationType::WorkOrderConsumption, [
            [$this->source->id, -4, 5, 1],
        ], $order->assigned_to);
        $this->assertDatabaseCount('work_order_parts', 1);
        $this->assertDatabaseHas('work_order_parts', [
            'work_order_id' => $order->id,
            'organization_id' => $this->organization->id,
            'site_id' => $this->source->id,
            'spare_part_id' => $this->part->id,
            'stock_movement_id' => $this->organization->stockMovements()->sole()->id,
            'quantity' => 4,
        ]);
    }

    private function stockOut(string $key): StockMovement
    {
        return $this->app->make(InventoryService::class)->recordMovement(
            $this->actor, $this->source->id, $this->part->id, StockOperationType::StockOut, 4, $key,
        );
    }

    private function transfer(string $key): StockOperation
    {
        return $this->app->make(InventoryService::class)->transfer(
            $this->actor, $this->source->id, $this->destination->id, $this->part->id, 4, $key,
        );
    }

    private function contend(Closure $first, string $contender, string $key, string $lockedTables, ?WorkOrder $workOrder = null, string $event = 'eloquent.created: '.StockMovement::class): array
    {
        $worker = new Process([
            PHP_BINARY,
            base_path('tests/Support/inventory-concurrency-worker.php'),
            $contender,
            (string) ($workOrder?->assigned_to ?? $this->actor->id),
            (string) $this->source->id,
            (string) $this->destination->id,
            (string) $this->part->id,
            $key,
            (string) ($workOrder?->id ?? 0),
        ], base_path(), timeout: 25);

        $started = false;
        $this->app['events']->listen($event, function () use ($worker, $lockedTables, &$started): void {
            // Start the contender once, while the first transaction still holds its locks.
            if (! $started) {
                $started = true;
                $worker->start();
                // The service is still inside its transaction and holds the required locks.
                $this->waitForLock($worker, $lockedTables);
            }
        });

        try {
            $winner = $first();
            $this->assertTrue($started, 'The first operation did not reach the synchronization point.');
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertSame(1, preg_match('/^result=(.+)$/m', $worker->getOutput(), $result));

            return [$winner, json_decode($result[1], true, 512, JSON_THROW_ON_ERROR)];
        } finally {
            $this->app['events']->forget($event);
            $worker->stop(0);
        }
    }

    private function waitForLock(Process $worker, string $tables): void
    {
        $holder = (int) $this->connection->scalar('select connection_id()');
        $deadline = hrtime(true) + 8_000_000_000;

        do {
            if (! $worker->isRunning()) {
                $this->fail('The contender exited while the first transaction held the lock. '.$worker->getErrorOutput());
            }

            if (preg_match('/^session=(\d+)\r?$/m', $worker->getOutput(), $session)) {
                $contender = (int) $session[1];
                $this->assertNotSame($holder, $contender);
                foreach ($this->connection->select('show full processlist') as $thread) {
                    if ((int) $thread->Id === $contender
                        && preg_match('/\b(?:into|from) `(?:'.$tables.')`/i', (string) $thread->Info)
                        && (int) $this->connection->scalar("select variable_value from information_schema.GLOBAL_STATUS where variable_name = 'INNODB_ROW_LOCK_CURRENT_WAITS'") > 0) {
                        return;
                    }
                }
            }

            usleep(20_000);
        } while (hrtime(true) < $deadline);

        $this->fail("MariaDB did not observe the contender waiting on {$tables} before the deadline.");
    }

    private function assertInsufficientStock(array $result): void
    {
        $this->assertSame([
            'status' => 'validation',
            'errors' => ['quantity' => ['Insufficient stock at this site.']],
            'attempts' => 1,
        ], $result);
    }

    private function assertInventory(int $source, int $destination, string $key, StockOperationType $type, array $movements, ?int $actorId = null): void
    {
        $this->assertSame([
            $this->destination->id => $destination,
            $this->source->id => $source,
        ], $this->organization->siteStocks()->orderBy('site_id')->pluck('quantity', 'site_id')->all());

        $operation = $this->organization->stockOperations()->sole();
        $this->assertSame($key, $operation->idempotency_key);
        $this->assertSame($type, $operation->type);
        $this->assertSame($actorId ?? $this->actor->id, $operation->actor_id);
        $this->assertSame($movements, $this->organization->stockMovements()->orderBy('id')
            ->get()->map(function (StockMovement $movement) use ($operation): array {
                $this->assertSame($operation->id, $movement->stock_operation_id);
                $this->assertSame($this->part->id, $movement->spare_part_id);

                return [$movement->site_id, $movement->quantity_change, $movement->quantity_before, $movement->quantity_after];
            })->all());
    }
}
