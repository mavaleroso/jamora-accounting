<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyClosingDeposit extends Model
{
    protected $fillable = [
        'daily_closing_id',
        'deposit_slip_no',
        'source_mode',
        'bank_account_id',
        'amount',
        'journal_entry_id',
        'intercompany_journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function dailyClosing(): BelongsTo
    {
        return $this->belongsTo(DailyClosing::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class)->withoutGlobalScope('entity');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function intercompanyJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'intercompany_journal_entry_id');
    }
}
