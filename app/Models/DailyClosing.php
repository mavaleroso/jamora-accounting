<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DailyClosing extends Model
{
    use BelongsToEntity;

    protected $fillable = [
        'entity_id',
        'cost_center_id',
        'closing_date',
        'report_no',
        'cash_collected',
        'cheque_collected',
        'pdc_collected',
        'card_collected',
        'gcash_collected',
        'bank_transfer_collected',
        'cash_counted',
        'short_over',
        'status',
        'journal_entry_id',
        'prepared_by',
        'prepared_at',
        'approved_by',
        'approved_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'closing_date' => 'date:Y-m-d',
            'cash_collected' => 'decimal:2',
            'cheque_collected' => 'decimal:2',
            'pdc_collected' => 'decimal:2',
            'card_collected' => 'decimal:2',
            'gcash_collected' => 'decimal:2',
            'bank_transfer_collected' => 'decimal:2',
            'cash_counted' => 'decimal:2',
            'short_over' => 'decimal:2',
            'prepared_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function preparedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(DailyClosingDeposit::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(CollectionReceipt::class);
    }
}
