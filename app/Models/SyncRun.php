<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of the optical sync. A run covers every entity (an order can post to more than one), so it is not
 * entity-scoped; entity_id is kept for older runs.
 */
class SyncRun extends Model
{
    protected $fillable = [
        'entity_id',
        'started_at',
        'finished_at',
        'status',
        'from_date',
        'to_date',
        'processed',
        'created_entries',
        'skipped',
        'failed',
        'message',
        'triggered_by',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'from_date' => 'date:Y-m-d',
            'to_date' => 'date:Y-m-d',
            'processed' => 'integer',
            'created_entries' => 'integer',
            'skipped' => 'integer',
            'failed' => 'integer',
        ];
    }

    public function triggeredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
