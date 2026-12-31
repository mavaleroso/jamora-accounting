<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceLine extends Model
{
    protected $fillable = [
        'invoice_id', 'line_no', 'pricing_cents', 'line_type', 'inventory_item_id', 'optical_item_ref', 'description', 'quantity', 'unit_price',
        'discount_type', 'discount_rate', 'discount_amount', 'discount_reason', 'vat_code',
        'gross_sales', 'net_discount', 'net_sales', 'vat_amount', 'amount', 'unit_cost', 'tax_code_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'pricing_cents' => 'array',
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'discount_rate' => 'decimal:4',
            'discount_amount' => 'decimal:2',
            'gross_sales' => 'decimal:2',
            'net_discount' => 'decimal:2',
            'net_sales' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'amount' => 'decimal:2',
            'unit_cost' => 'decimal:2',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
