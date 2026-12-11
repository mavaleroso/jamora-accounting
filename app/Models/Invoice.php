<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use SoftDeletes, BelongsToEntity;

    protected $fillable = [
        'entity_id', 'cost_center_id', 'partner_id', 'invoice_no', 'bir_si_or_no', 'job_slip_no', 'invoice_date', 'due_date',
        'pricing_type', 'status', 'is_senior_pwd', 'is_vat_exempt', 'senior_pwd_name', 'senior_pwd_id_no',
        'subtotal', 'vatable_sales', 'vat_exempt_sales', 'discount_amount', 'regular_discount_total', 'senior_pwd_discount_total',
        'vat_amount', 'total_amount', 'amount_paid', 'balance_due', 'source_system', 'source_type',
        'source_id', 'optical_order_id', 'optical_sync_status', 'optical_sync_note', 'is_opening_balance', 'journal_entry_id', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'is_senior_pwd' => 'boolean',
            'is_vat_exempt' => 'boolean',
            'is_opening_balance' => 'boolean',
            'subtotal' => 'decimal:2',
            'vatable_sales' => 'decimal:2',
            'vat_exempt_sales' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'regular_discount_total' => 'decimal:2',
            'senior_pwd_discount_total' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'balance_due' => 'decimal:2',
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

    public function receivables(): HasMany
    {
        return $this->hasMany(InvoiceReceivable::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
