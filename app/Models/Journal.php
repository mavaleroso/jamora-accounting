<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntity;
use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Journal extends Model
{
    use BelongsToEntity, TracksCreator;

    protected $fillable = [
        'entity_id',
        'code',
        'name',
        'type',
        'default_account_id',
        'sequence_prefix',
        'next_sequence',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'next_sequence' => 'integer',
        ];
    }

    public function defaultAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'default_account_id');
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }
}
