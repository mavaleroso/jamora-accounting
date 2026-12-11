<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollectionReceipt extends Model
{
    use BelongsToEntity;

    protected $fillable = [
        'entity_id',
        'cost_center_id',
        'receipt_no',
        'receipt_date',
        'partner_id',
        'payment_method',
        'amount_received',
        'tax_withheld',
        'bir_2307_received',
        'amount_applied',
        'reference',
        'cheque_bank',
        'cheque_date',
        'cheque_status',
        'matured_journal_entry_id',
        'bank_account_id',
        'daily_closing_id',
        'is_opening_balance',
        'status',
        'journal_entry_id',
        'received_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date:Y-m-d',
            'cheque_date' => 'date:Y-m-d',
            'amount_received' => 'decimal:2',
            'tax_withheld' => 'decimal:2',
            'bir_2307_received' => 'boolean',
            'amount_applied' => 'decimal:2',
            'is_opening_balance' => 'boolean',
        ];
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function dailyClosing(): BelongsTo
    {
        return $this->belongsTo(DailyClosing::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function maturedJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'matured_journal_entry_id');
    }

    public function receivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }
}
