<?php

namespace App\Models;

use App\Enums\StockOperationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOperation extends Model
{
    public const UPDATED_AT = null;

    public const IDEMPOTENCY_KEY_MAX_LENGTH = 128;

    protected $fillable = [
        'organization_id',
        'actor_id',
        'type',
        'idempotency_key',
        'request_fingerprint',
    ];

    protected function casts(): array
    {
        return ['type' => StockOperationType::class];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
