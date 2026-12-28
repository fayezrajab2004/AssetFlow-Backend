<?php

namespace App\Models;

use App\Enums\AssetStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Asset extends Model
{
    protected $fillable = [
        'site_id',
        'name',
        'code',
        'type',
        'status',
        'description',
        'manufacturer',
        'model',
        'serial_number',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function criticalServices(): BelongsToMany
    {
        return $this->belongsToMany(
            CriticalService::class,
            'asset_service',
            'asset_id',
            'service_id',
        );
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function workOrders(): HasManyThrough
    {
        return $this->hasManyThrough(WorkOrder::class, Issue::class);
    }

    protected function casts(): array
    {
        return [
            'status' => AssetStatus::class,
        ];
    }
}
