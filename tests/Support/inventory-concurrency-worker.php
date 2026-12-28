<?php

use App\Enums\StockOperationType;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\Support\IsolatedMariaDb;

require dirname(__DIR__, 2).'/vendor/autoload.php';

try {
    if (getenv('ASSETFLOW_MYSQL_CONCURRENCY') !== '1' || $argc !== 8) {
        throw new RuntimeException('The Inventory concurrency worker requires an explicit test invocation.');
    }

    [, $operation, $actorId, $source, $destination, $part, $key, $workOrder] = $argv;
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $connection = IsolatedMariaDb::connection($app);
    $connection->statement('set session innodb_lock_wait_timeout = 15');
    $actor = User::findOrFail((int) $actorId);
    $inventory = $app->make(InventoryService::class);
    $attempts = 0;
    $app['events']->listen(TransactionBeginning::class, static function (TransactionBeginning $event) use ($connection, &$attempts): void {
        if ($event->connection === $connection && $connection->transactionLevel() === 1) {
            $attempts++;
        }
    });

    echo 'session='.$connection->scalar('select connection_id()').PHP_EOL;
    flush();

    if (in_array($operation, ['consume', 'complete'], true)) {
        $app['auth']->guard('web')->setUser($actor);
        $path = '/api/work-orders/'.(int) $workOrder;
        $request = $operation === 'consume'
            ? Request::create($path.'/parts-consumption', 'POST', ['spare_part_id' => (int) $part, 'quantity' => 4, 'idempotency_key' => $key])
            : Request::create($path.'/status', 'PATCH', ['status' => 'completed']);
        $request->headers->set('Accept', 'application/json');
        $response = $app->make(HttpKernel::class)->handle($request);
        $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $outcome = [
            'http' => $response->getStatusCode(),
            'id' => $body['data']['id'] ?? null,
            'replayed' => $body['replayed'] ?? null,
            'errors' => $body['errors'] ?? null,
        ];
        echo 'result='.json_encode($outcome + ['attempts' => $attempts], JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }

    try {
        $result = match ($operation) {
            'stock_out' => $inventory->recordMovement($actor, (int) $source, (int) $part, StockOperationType::StockOut, 4, $key),
            'transfer' => $inventory->transfer($actor, (int) $source, (int) $destination, (int) $part, 4, $key),
        };
        $outcome = ['status' => 'success', 'id' => $result->getKey()];
    } catch (ValidationException $exception) {
        $outcome = ['status' => 'validation', 'errors' => $exception->errors()];
    }

    echo 'result='.json_encode($outcome + ['attempts' => $attempts], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    $driverError = $exception instanceof PDOException ? ($exception->errorInfo[1] ?? null) : null;
    fwrite(STDERR, 'Inventory concurrency worker failed: '.$exception::class.' (code '.($driverError ?? $exception->getCode()).').'.PHP_EOL);
    exit(1);
}
