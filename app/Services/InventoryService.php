<?php

namespace App\Services;

use App\Enums\StockOperationType;
use App\Models\Site;
use App\Models\SiteStock;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class InventoryService
{
    public function recordMovement(
        User $actor,
        int $siteId,
        int $sparePartId,
        StockOperationType $type,
        int $quantity,
        string $idempotencyKey,
    ): StockMovement {
        $this->validateQuantity($quantity);
        $change = match ($type) {
            StockOperationType::StockIn => $quantity,
            StockOperationType::StockOut => -$quantity,
            StockOperationType::Transfer, StockOperationType::WorkOrderConsumption => throw ValidationException::withMessages(['type' => 'Choose stock_in or stock_out.']),
        };

        $organizationId = (int) $actor->organization_id;
        $payload = [$siteId, $sparePartId, $type->value, $quantity];

        return DB::transaction(function () use ($actor, $organizationId, $siteId, $sparePartId, $type, $change, $idempotencyKey, $payload): StockMovement {
            Site::where('organization_id', $organizationId)->findOrFail($siteId);
            SparePart::where('organization_id', $organizationId)->findOrFail($sparePartId);

            $operation = $this->claimOperation($actor, $type, $idempotencyKey, $payload);
            $stockKey = [
                'organization_id' => $organizationId,
                'site_id' => $siteId,
                'spare_part_id' => $sparePartId,
            ];

            if (! $operation->wasRecentlyCreated) {
                return $operation->movements()->where($stockKey)->sharedLock()->firstOrFail()
                    ->setRelation('operation', $operation);
            }

            return $this->applyMovement($operation, $this->lockStock($stockKey), $change);
        }, attempts: 3);
    }

    public function transfer(
        User $actor,
        int $fromSiteId,
        int $toSiteId,
        int $sparePartId,
        int $quantity,
        string $idempotencyKey,
    ): StockOperation {
        $this->validateQuantity($quantity);
        if ($fromSiteId === $toSiteId) {
            throw ValidationException::withMessages(['to_site_id' => 'The destination site must differ from the source site.']);
        }

        $organizationId = (int) $actor->organization_id;
        $type = StockOperationType::Transfer;
        $payload = [$fromSiteId, $toSiteId, $sparePartId, $type->value, $quantity];
        $siteIds = [$fromSiteId, $toSiteId];
        sort($siteIds, SORT_NUMERIC);

        return DB::transaction(function () use ($actor, $organizationId, $fromSiteId, $toSiteId, $siteIds, $sparePartId, $quantity, $idempotencyKey, $type, $payload): StockOperation {
            abort_unless(Site::where('organization_id', $organizationId)->whereKey($siteIds)->count() === 2, 404);
            SparePart::where('organization_id', $organizationId)->findOrFail($sparePartId);

            $operation = $this->claimOperation($actor, $type, $idempotencyKey, $payload);
            if (! $operation->wasRecentlyCreated) {
                $movements = $operation->movements()
                    ->where('organization_id', $organizationId)
                    ->where('spare_part_id', $sparePartId)
                    ->whereIn('site_id', $siteIds)
                    ->orderBy('id')
                    ->sharedLock()
                    ->get();

                abort_unless($movements->count() === 2, 404);

                return $operation->setRelation('movements', $movements->each->setRelation('operation', $operation));
            }

            // Acquire both balances in site ID order, regardless of transfer direction.
            $stocks = [];
            foreach ($siteIds as $siteId) {
                $stocks[$siteId] = $this->lockStock([
                    'organization_id' => $organizationId,
                    'site_id' => $siteId,
                    'spare_part_id' => $sparePartId,
                ]);
            }

            $source = $this->applyMovement($operation, $stocks[$fromSiteId], -$quantity);
            $destination = $this->applyMovement($operation, $stocks[$toSiteId], $quantity);

            return $operation->setRelation('movements', collect([$source, $destination]));
        }, attempts: 3);
    }

    /**
     * The caller must lock and load the full work order and resolve the source site within its transaction.
     *
     * @return array{movement: StockMovement, replayed: bool}
     */
    public function deductForWorkOrder(
        User $actor,
        WorkOrder $lockedOrder,
        int $siteId,
        int $sparePartId,
        int $quantity,
        string $idempotencyKey,
    ): array {
        $connection = DB::connection();
        if ($connection->transactionLevel() === 0 || $connection !== $lockedOrder->getConnection()) {
            throw new LogicException('Work order deductions require an active transaction on the work order connection.');
        }

        $this->validateQuantity($quantity);
        abort_unless($actor->exists && $actor->role === 'technician' && $actor->status === 'active', 403);
        $organizationId = (int) $actor->organization_id;
        abort_unless($lockedOrder->exists && (int) $lockedOrder->getRawOriginal('organization_id') === $organizationId, 404);
        abort_unless((int) $lockedOrder->getRawOriginal('assigned_to') === (int) $actor->id, 403);

        $type = StockOperationType::WorkOrderConsumption;
        $payload = [$type->value, $lockedOrder->getKey(), $sparePartId, $quantity];

        // This savepoint rolls back a failed deduction without committing the caller's transaction.
        return $connection->transaction(function () use ($actor, $lockedOrder, $organizationId, $siteId, $sparePartId, $quantity, $idempotencyKey, $type, $payload): array {
            Site::where('organization_id', $organizationId)->findOrFail($siteId);
            SparePart::where('organization_id', $organizationId)->findOrFail($sparePartId);

            $operation = $this->claimOperation($actor, $type, $idempotencyKey, $payload);
            if (! $operation->wasRecentlyCreated) {
                $movement = $operation->movements()
                    ->where('organization_id', $organizationId)
                    ->where('spare_part_id', $sparePartId)
                    ->sharedLock()
                    ->firstOrFail()
                    ->setRelation('operation', $operation);

                return ['movement' => $movement, 'replayed' => true];
            }

            // The legacy schema supports only internal work orders.
            abort_unless($lockedOrder->getRawOriginal('maintenance_type', 'internal') === 'internal'
                && $lockedOrder->getRawOriginal('status') === 'in_progress', 409,
                'Parts can only be deducted for an internal work order in progress.');

            $stock = $this->lockStock([
                'organization_id' => $organizationId,
                'site_id' => $siteId,
                'spare_part_id' => $sparePartId,
            ]);

            return ['movement' => $this->applyMovement($operation, $stock, -$quantity), 'replayed' => false];
        });
    }

    private function validateQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > SiteStock::MAX_QUANTITY) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be a positive integer within the stock range.']);
        }
    }

    private function claimOperation(
        User $actor,
        StockOperationType $type,
        string $idempotencyKey,
        array $payload,
    ): StockOperation {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || Str::length($idempotencyKey) > StockOperation::IDEMPOTENCY_KEY_MAX_LENGTH) {
            throw ValidationException::withMessages(['idempotency_key' => 'Provide an idempotency key of at most 128 characters.']);
        }

        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $key = ['organization_id' => $actor->organization_id, 'idempotency_key' => $idempotencyKey];

        try {
            // A savepoint keeps the outer transaction usable after a duplicate insert.
            return DB::transaction(fn () => StockOperation::create($key + [
                'actor_id' => $actor->id,
                'type' => $type,
                'request_fingerprint' => $fingerprint,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            // Read the winning transaction's row even if an earlier query established a snapshot.
            $operation = StockOperation::where($key)->sharedLock()->first() ?? throw $exception;
            abort_unless(hash_equals($operation->request_fingerprint, $fingerprint), 409,
                'This idempotency key has already been used for a different stock operation.');

            return $operation;
        }
    }

    private function lockStock(array $stockKey): SiteStock
    {
        $now = now();

        // Let the unique site/part key serialize creation without replacing an existing balance or threshold.
        DB::table('site_stocks')->upsert($stockKey + [
            'created_at' => $now,
            'updated_at' => $now,
        ], ['site_id', 'spare_part_id'], ['site_id']);

        return SiteStock::where($stockKey)->lockForUpdate()->firstOrFail();
    }

    private function applyMovement(StockOperation $operation, SiteStock $stock, int $change): StockMovement
    {
        $before = $stock->quantity;
        $after = $before + $change;

        if ($after < 0 || $after > SiteStock::MAX_QUANTITY) {
            throw ValidationException::withMessages([
                'quantity' => $after < 0 ? 'Insufficient stock at this site.' : 'The resulting stock exceeds the maximum quantity.',
            ]);
        }

        $stock->update(['quantity' => $after]);

        return $operation->movements()->create([
            'organization_id' => $stock->organization_id,
            'site_id' => $stock->site_id,
            'spare_part_id' => $stock->spare_part_id,
            'quantity_change' => $change,
            'quantity_before' => $before,
            'quantity_after' => $after,
        ])->setRelation('operation', $operation);
    }
}
