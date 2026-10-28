<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IssueAiAnalysis extends Model
{
    protected $fillable = [
        'issue_id',
        'category',
        'severity',
        'possible_causes',
        'suggested_checks',
        'status',
        'analyzed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'possible_causes' => 'array',
            'suggested_checks' => 'array',
            'analyzed_at' => 'datetime',
        ];
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
