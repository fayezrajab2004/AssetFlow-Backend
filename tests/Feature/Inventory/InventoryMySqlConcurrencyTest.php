<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockOperationType;
use App\Models\Organization;
use App\Models\Site;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\User;
use App\Services\InventoryService;
use Closure;
use Illuminate\Database\Connection;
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
            ->whereIn('TABLE_NAME', ['site_stocks', 'stock_operations', 'stock_movements'])
            ->pluck('ENGINE')->all();
        $this->assertSame(['InnoDB', 'InnoDB', 'InnoDB'], $engines);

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
                    foreach (['stock_movements', 'stock_operations', 'site_stocks', 'spare_parts', 'sites', 'users'] as $table) {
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

    private function contend(Closure $first, string $contender, string $key, string $lockedTable): array
    {
        $worker = new Process([
            PHP_BINARY,
            base_path('tests/Support/inventory-concurrency-worker.php'),
            $contender,
            (string) $this->actor->id,
            (string) $this->source->id,
            (string) $this->destination->id,
            (string) $this->part->id,
            $key,
        ], base_path(), timeout: 25);

        $started = false;
        $event = 'eloquent.created: '.StockMovement::class;
        $this->app['events']->listen($event, function () use ($worker, $lockedTable, &$started): void {
            // A transfer writes two movements. Start the contender at the first insert only.
            if (! $started) {
                $started = true;
                $worker->start();
                // The service is still inside its transaction and holds the required locks.
                $this->waitForConflictingInsert($worker, $lockedTable);
            }
        });

        try {
            $winner = $first();
            $this->assertTrue($started, 'The winning operation did not insert a movement.');
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertSame(1, preg_match('/^result=(.+)$/m', $worker->getOutput(), $result));

            return [$winner, json_decode($result[1], true, 512, JSON_THROW_ON_ERROR)];
        } finally {
            $this->app['events']->forget($event);
            $worker->stop(0);
        }
    }

    private function waitForConflictingInsert(Process $worker, string $table): void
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
                        && str_starts_with(strtolower((string) $thread->Info), 'insert into `'.$table.'`')
                        && (int) $this->connection->scalar("select variable_value from information_schema.GLOBAL_STATUS where variable_name = 'INNODB_ROW_LOCK_CURRENT_WAITS'") > 0) {
                        return;
                    }
                }
            }

            usleep(20_000);
        } while (hrtime(true) < $deadline);

        $this->fail("MariaDB did not observe the contender inserting into {$table} before the deadline.");
    }

    private function assertInsufficientStock(array $result): void
    {
        $this->assertSame([
            'status' => 'validation',
            'errors' => ['quantity' => ['Insufficient stock at this site.']],
            'attempts' => 1,
        ], $result);
    }

    private function assertInventory(int $source, int $destination, string $key, StockOperationType $type, array $movements): void
    {
        $this->assertSame([
            $this->destination->id => $destination,
            $this->source->id => $source,
        ], $this->organization->siteStocks()->orderBy('site_id')->pluck('quantity', 'site_id')->all());

        $operation = $this->organization->stockOperations()->sole();
        $this->assertSame($key, $operation->idempotency_key);
        $this->assertSame($type, $operation->type);
        $this->assertSame($this->actor->id, $operation->actor_id);
        $this->assertSame($movements, $this->organization->stockMovements()->orderBy('id')
            ->get()->map(function (StockMovement $movement) use ($operation): array {
                $this->assertSame($operation->id, $movement->stock_operation_id);
                $this->assertSame($this->part->id, $movement->spare_part_id);

                return [$movement->site_id, $movement->quantity_change, $movement->quantity_before, $movement->quantity_after];
            })->all());
    }
}
