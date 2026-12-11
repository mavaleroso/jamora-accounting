<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoicePayment extends Model
{
    use BelongsToEntity;

    protected $fillable = [
        'entity_id', 'invoice_id', 'collection_receipt_id', 'invoice_receivable_id', 'partner_id',
        'paid_date', 'amount', 'tax_withheld', 'amount_applied', 'payment_method', 'reference',
        'bank_account_id', 'customer_deposit_id', 'journal_entry_id', 'received_by',
    ];

    protected function casts(): array
    {
        return [
            'paid_date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
            'tax_withheld' => 'decimal:2',
            'amount_applied' => 'decimal:2',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function collectionReceipt(): BelongsTo
    {
        return $this->belongsTo(CollectionReceipt::class);
    }

    public function invoiceReceivable(): BelongsTo
    {
        return $this->belongsTo(InvoiceReceivable::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }
}
