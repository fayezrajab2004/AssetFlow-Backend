<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteStock extends Model
{
    public const MAX_QUANTITY = 4_294_967_295;

    protected $fillable = [
        'organization_id',
        'site_id',
        'spare_part_id',
        'quantity',
        'minimum_stock_level',
    ];

    protected $attributes = [
        'quantity' => 0,
        'minimum_stock_level' => 0,
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'minimum_stock_level' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class);
    }

    public function stockStatus(): string
    {
        return match (true) {
            $this->quantity === 0 => 'out_of_stock',
            $this->quantity <= $this->minimum_stock_level => 'low_stock',
            default => 'in_stock',
        };
    }
}
