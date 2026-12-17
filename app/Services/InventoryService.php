<?php

namespace App\Services;

use App\Enums\StockOperationType;
use App\Models\Site;
use App\Models\SiteStock;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StockOperation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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
        if ($quantity < 1 || $quantity > SiteStock::MAX_QUANTITY) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be a positive integer within the stock range.']);
        }

        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || Str::length($idempotencyKey) > StockOperation::IDEMPOTENCY_KEY_MAX_LENGTH) {
            throw ValidationException::withMessages(['idempotency_key' => 'Provide an idempotency key of at most 128 characters.']);
        }

        $organizationId = (int) $actor->organization_id;
        $fingerprint = hash('sha256', json_encode([$siteId, $sparePartId, $type->value, $quantity], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $organizationId, $siteId, $sparePartId, $type, $quantity, $idempotencyKey, $fingerprint): StockMovement {
            Site::where('organization_id', $organizationId)->findOrFail($siteId);
            SparePart::where('organization_id', $organizationId)->findOrFail($sparePartId);

            $operation = $this->claimOperation($actor, $organizationId, $type, $idempotencyKey, $fingerprint);
            $stockKey = [
                'organization_id' => $organizationId,
                'site_id' => $siteId,
                'spare_part_id' => $sparePartId,
            ];

            if (! $operation->wasRecentlyCreated) {
                abort_unless(hash_equals($operation->request_fingerprint, $fingerprint), 409,
                    'This idempotency key has already been used for a different stock operation.');

                return $operation->movements()->where($stockKey)->sharedLock()->firstOrFail()
                    ->setRelation('operation', $operation);
            }

            // Claim the operation first. For multiple stock rows, acquire them in (site_id, spare_part_id) order.
            $stock = $this->lockStock($stockKey);
            $change = match ($type) {
                StockOperationType::StockIn => $quantity,
                StockOperationType::StockOut => -$quantity,
            };
            $before = $stock->quantity;
            $after = $before + $change;

            if ($after < 0 || $after > SiteStock::MAX_QUANTITY) {
                throw ValidationException::withMessages([
                    'quantity' => $after < 0 ? 'Insufficient stock at this site.' : 'The resulting stock exceeds the maximum quantity.',
                ]);
            }

            $stock->update(['quantity' => $after]);

            return $operation->movements()->create($stockKey + [
                'quantity_change' => $change,
                'quantity_before' => $before,
                'quantity_after' => $after,
            ])->setRelation('operation', $operation);
        }, attempts: 3);
    }

    private function claimOperation(
        User $actor,
        int $organizationId,
        StockOperationType $type,
        string $idempotencyKey,
        string $fingerprint,
    ): StockOperation {
        $key = ['organization_id' => $organizationId, 'idempotency_key' => $idempotencyKey];

        try {
            // A savepoint keeps the outer transaction usable after a duplicate insert.
            return DB::transaction(fn () => StockOperation::create($key + [
                'actor_id' => $actor->id,
                'type' => $type,
                'request_fingerprint' => $fingerprint,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            // Read the winning transaction's row even if an earlier query established a snapshot.
            return StockOperation::where($key)->sharedLock()->first() ?? throw $exception;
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
}
