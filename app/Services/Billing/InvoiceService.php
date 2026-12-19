<?php

namespace App\Services\Billing;

use App\Models\Account;
use App\Models\CustomerDeposit;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\InvoiceReceivable;
use App\Models\Journal;
use App\Models\Partner;
use App\Models\PartnerBalance;
use App\Models\User;
use App\Services\Accounting\CashMovementService;
use App\Services\Optical\OpticalInvoiceWriter;
use App\Support\EntityContext;
use App\Support\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceService
{
    /** Senior citizen / PWD discount rate (RA 9994 / RA 10754), applied to the VAT-exclusive price. */
    public const SENIOR_PWD_DISCOUNT_RATE = 0.20;

    /** Line types booked to Service Revenue (4010) rather than Sales Revenue (4000). */
    public const SERVICE_LINE_TYPES = ['service', 'edging', 'repair', 'eye_exam'];

    public const DISCOUNT_TYPES = ['none', 'regular', 'senior_pwd', 'no_charge'];

    public function __construct(
        protected CashMovementService $cash,
        protected CollectionReceiptService $collections,
        protected OpticalInvoiceWriter $opticalWriter,
    ) {}

    public function create(array $data, array $lines, int $userId): Invoice
    {
        return DB::transaction(function () use ($data, $lines, $userId) {
            $entityVatRegistered = app(EntityContext::class)->current()?->vatRegistered() ?? true;
            $vatExemptHeader = (bool) ($data['is_vat_exempt'] ?? false) || ! $entityVatRegistered;
            $seniorHeader = (bool) ($data['is_senior_pwd'] ?? false);
            $vatRate = (float) config('accounting.vat_rate', 0.12);

            $computedLines = [];
            $hasSeniorLine = $seniorHeader;
            $hasExplicitDiscountTypes = false;
            foreach ($lines as $i => $line) {
                if (! empty($line['discount_type'])) {
                    $hasExplicitDiscountTypes = true;
                }
                $discountType = $this->resolveLineDiscountType($line, $seniorHeader);
                if ($discountType === 'senior_pwd') {
                    $hasSeniorLine = true;
                }
                if (in_array($discountType, ['regular', 'no_charge'], true) && array_key_exists('discount_type', $line)) {
                    $reason = trim((string) ($line['discount_reason'] ?? $line['notes'] ?? ''));
                    if ($reason === '') {
                        throw ValidationException::withMessages([
                            "lines.{$i}.discount_reason" => 'A reason is required for a '.($discountType === 'no_charge' ? 'No charge' : 'Regular discount').' line.',
                        ]);
                    }
                }

                $computedLines[] = [
                    ...$line,
                    '_explicit_discount_type' => ! empty($line['discount_type']),
                    ...$this->computeLine($line, $vatRate, ! $vatExemptHeader, $seniorHeader),
                ];
            }

            if ($hasSeniorLine && array_key_exists('senior_pwd_id_no', $data)) {
                if (empty(trim((string) ($data['senior_pwd_name'] ?? ''))) || empty(trim((string) ($data['senior_pwd_id_no'] ?? '')))) {
                    throw ValidationException::withMessages([
                        'senior_pwd_id_no' => 'Senior / PWD name and ID number are required when a Senior / PWD discount is used.',
                    ]);
                }
            }

            $jobSlipNo = isset($data['job_slip_no']) ? trim((string) $data['job_slip_no']) : '';
            if ($jobSlipNo !== '') {
                $existingSlip = Invoice::query()
                    ->where('job_slip_no', $jobSlipNo)
                    ->where('status', '!=', 'void')
                    ->first(['id', 'invoice_no']);
                if ($existingSlip) {
                    throw ValidationException::withMessages([
                        'job_slip_no' => "Job slip {$jobSlipNo} has already been billed on invoice {$existingSlip->invoice_no}.",
                    ]);
                }
            }

            $opticalOrderId = ! empty($data['optical_order_id']) ? (int) $data['optical_order_id'] : null;
            if ($opticalOrderId !== null) {
                $existingOrderInvoice = Invoice::query()
                    ->where('optical_order_id', $opticalOrderId)
                    ->where('status', '!=', 'void')
                    ->first(['id', 'invoice_no']);
                if ($existingOrderInvoice) {
                    throw ValidationException::withMessages([
                        'job_slip_no' => "Optical POS order #{$opticalOrderId} has already been billed on invoice {$existingOrderInvoice->invoice_no}.",
                    ]);
                }
            }

            $totals = $this->summarizeComputedLines($computedLines);

            // Validate split payers (Patient share + Payer share(s) must equal Total due — PDF Section 3.4).
            $receivableShares = $this->resolveReceivableShares($data, (int) $data['partner_id'], $totals['total_amount']);

            // Section 3.2: Regular discount above owner threshold requires approver (journals.approve) to confirm/post.
            $exceededPct = $this->linesExceedDiscountThreshold($computedLines);
            $canApproveDiscount = $exceededPct === null || (bool) User::query()->find($userId)?->can('journals.approve');
            $paidToday = round((float) ($data['amount_paid_today'] ?? 0), 2);
            if ($exceededPct !== null && ! $canApproveDiscount && $paidToday > 0) {
                $threshold = app(SystemSettings::class)->regularDiscountApprovalThresholdPct();
                throw ValidationException::withMessages([
                    'lines' => "Regular discount ({$exceededPct}%) exceeds the {$threshold}% owner approval limit. Save as draft for approval before recording release-day payment.",
                ]);
            }

            $invoice = Invoice::query()->create([
                'cost_center_id' => $data['cost_center_id'] ?? null,
                'partner_id' => $data['partner_id'],
                'invoice_no' => $data['invoice_no'],
                'bir_si_or_no' => $data['bir_si_or_no'] ?? $data['invoice_no'],
                'job_slip_no' => $data['job_slip_no'] ?? null,
                'optical_order_id' => $opticalOrderId,
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? $data['invoice_date'],
                'pricing_type' => $data['pricing_type'] ?? 'retail',
                'is_senior_pwd' => $hasSeniorLine,
                'is_vat_exempt' => $vatExemptHeader || ($totals['vatable_sales'] <= 0 && $totals['vat_exempt_sales'] > 0),
                'senior_pwd_name' => $data['senior_pwd_name'] ?? null,
                'senior_pwd_id_no' => $data['senior_pwd_id_no'] ?? null,
                'subtotal' => $totals['subtotal'],
                'vatable_sales' => $totals['vatable_sales'],
                'vat_exempt_sales' => $totals['vat_exempt_sales'],
                'discount_amount' => $totals['discount_amount'],
                'regular_discount_total' => $totals['regular_discount_total'],
                'senior_pwd_discount_total' => $totals['senior_pwd_discount_total'],
                'vat_amount' => $totals['vat_amount'],
                'total_amount' => $totals['total_amount'],
                'amount_paid' => 0,
                'balance_due' => $totals['total_amount'],
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($computedLines as $i => $line) {
                $rawItemId = $line['inventory_item_id'] ?? null;
                $opticalRef = filled($line['optical_item_ref'] ?? null)
                    ? (string) $line['optical_item_ref']
                    : (is_string($rawItemId) && str_starts_with($rawItemId, 'opt:') ? $rawItemId : null);

                InvoiceLine::query()->create([
                    'invoice_id' => $invoice->id,
                    'line_no' => $i + 1,
                    'line_type' => $line['line_type'] ?? 'product',
                    'inventory_item_id' => ! empty($rawItemId) && is_numeric($rawItemId) ? (int) $rawItemId : null,
                    'optical_item_ref' => $opticalRef,
                    'description' => $line['description'],
                    'quantity' => is_numeric($line['quantity'] ?? null) ? (float) $line['quantity'] : 1,
                    'unit_price' => is_numeric($line['unit_price'] ?? null) ? (float) $line['unit_price'] : 0,
                    'discount_type' => $line['discount_type'],
                    'discount_rate' => is_numeric($line['discount_rate'] ?? null) ? (float) $line['discount_rate'] : null,
                    'discount_amount' => is_numeric($line['discount_amount'] ?? null) ? (float) $line['discount_amount'] : 0,
                    'discount_reason' => filled($line['discount_reason'] ?? null) ? (string) $line['discount_reason'] : null,
                    'vat_code' => $line['vat_code'],
                    'gross_sales' => $line['gross_sales'],
                    'net_discount' => $line['net_discount'],
                    'net_sales' => $line['net_sales'],
                    'vat_amount' => $line['vat_amount'],
                    'amount' => $line['amount'],
                    'unit_cost' => is_numeric($line['unit_cost'] ?? null) ? (float) $line['unit_cost'] : 0,
                    'tax_code_id' => is_numeric($line['tax_code_id'] ?? null) ? (int) $line['tax_code_id'] : null,
                    'notes' => filled($line['notes'] ?? null) ? (string) $line['notes'] : null,
                ]);
            }

            foreach ($receivableShares as $share) {
                InvoiceReceivable::query()->create([
                    'invoice_id' => $invoice->id,
                    'partner_id' => $share['partner_id'],
                    'role' => $share['role'],
                    'amount_billed' => $share['amount'],
                    'amount_paid' => 0,
                    'balance_due' => $share['amount'],
                    'status' => $share['amount'] <= 0 ? 'paid' : 'open',
                ]);
            }

            // When post_immediately or amount_paid_today is provided, confirm and optionally record the release-day payment.
            // If a Regular discount exceeds the approval threshold and the user lacks journals.approve, leave as draft.
            if ($canApproveDiscount && (! empty($data['post_immediately']) || $paidToday > 0)) {
                $invoice = $this->confirm($invoice, $userId);

                if ($paidToday > 0) {
                    $targetPayerId = ! empty($data['payment_payer_id_today']) ? (int) $data['payment_payer_id_today'] : null;
                    $targetRec = ($targetPayerId
                        ? $invoice->receivables()->where('partner_id', $targetPayerId)->first()
                        : null)
                        ?? $invoice->receivables()->where('role', 'patient')->where('balance_due', '>', 0)->first()
                        ?? $invoice->receivables()->where('balance_due', '>', 0)->first()
                        ?? $invoice->receivables()->first();

                    $this->collections->create([
                        'cost_center_id' => $invoice->cost_center_id,
                        'receipt_date' => $invoice->invoice_date->toDateString(),
                        'partner_id' => $targetRec ? $targetRec->partner_id : $invoice->partner_id,
                        'payment_method' => $data['payment_method_today'] ?? 'cash',
                        'amount_received' => $paidToday,
                        'tax_withheld' => 0,
                        'reference' => $data['payment_reference_today'] ?? ($invoice->bir_si_or_no ?: $invoice->invoice_no),
                        'cheque_bank' => $data['cheque_bank_today'] ?? null,
                        'cheque_date' => $data['cheque_date_today'] ?? null,
                        'bank_account_id' => $data['bank_account_id_today'] ?? null,
                        'allocations' => [[
                            'invoice_id' => $invoice->id,
                            'invoice_receivable_id' => $targetRec?->id,
                            'amount_applied' => $paidToday,
                        ]],
                    ], $userId);
                }
            }

            return $invoice->fresh(['lines', 'partner', 'costCenter', 'receivables.partner', 'payments']);
        });
    }

    /**
     * Recognise the sale (PDF Section 3.3, 3.4 & 3.5):
     *  - Dr Receivable per debtor share (Patient and/or Payer(s), e.g. PhilHealth YAKAP)
     *  - Dr Sales Discounts (4100) for regular net-of-VAT discounts
     *  - Dr Senior Citizen / PWD Discounts (4110) for statutory 20% discounts
     *  - Cr Sales (4000 / 4005 / 4010) for VATable gross sales (net of VAT)
     *  - Cr Sales – VAT-Exempt (4020) for VAT-exempt sales
     *  - Cr Output VAT (2100)
     *  - Plus Cost of Goods Sold (Dr 5000 COGS, Cr 1200 Inventory) if product lines carry a unit_cost.
     */
    public function confirm(Invoice $invoice, int $userId): Invoice
    {
        if ($invoice->status !== 'draft') {
            throw ValidationException::withMessages(['invoice' => 'Only draft invoices can be confirmed.']);
        }

        $invoice->loadMissing(['lines', 'receivables']);

        // Section 3.2: Regular discounts above the owner's threshold require an approver (journals.approve) to confirm.
        $exceededPct = $this->exceedsRegularDiscountThreshold($invoice);
        if ($exceededPct !== null && ! User::query()->find($userId)?->can('journals.approve')) {
            $threshold = app(SystemSettings::class)->regularDiscountApprovalThresholdPct();
            throw ValidationException::withMessages([
                'invoice' => "This invoice has a Regular discount ({$exceededPct}%) above the {$threshold}% limit and requires owner/approver confirmation.",
            ]);
        }

        return DB::transaction(function () use ($invoice, $userId) {
            $invoice->loadMissing(['lines', 'receivables']);
            $ar = $this->account('1100');
            $regularDiscountsAccount = $this->account('4100');
            $seniorDiscountsAccount = Account::query()->where('code', '4110')->first() ?? $regularDiscountsAccount;
            $vatAccount = $this->account('2100');
            $journal = Journal::query()->where('code', 'SJ')->firstOrFail();
            $costCenterId = $invoice->cost_center_id;

            // Ensure receivable shares exist even for legacy invoices created directly.
            $receivables = $invoice->receivables;
            if ($receivables->isEmpty() && (float) $invoice->total_amount > 0) {
                $rec = InvoiceReceivable::query()->create([
                    'invoice_id' => $invoice->id,
                    'partner_id' => $invoice->partner_id,
                    'role' => 'patient',
                    'amount_billed' => (float) $invoice->total_amount,
                    'amount_paid' => 0,
                    'balance_due' => (float) $invoice->total_amount,
                    'status' => 'open',
                ]);
                $receivables = collect([$rec]);
            }

            $lines = [];
            foreach ($receivables as $rec) {
                $amt = round((float) $rec->amount_billed, 2);
                if ($amt <= 0) {
                    continue;
                }
                $lines[] = [
                    'account_id' => $ar->id,
                    'debit' => $amt,
                    'credit' => 0,
                    'memo' => 'AR '.($invoice->bir_si_or_no ?: $invoice->invoice_no),
                    'cost_center_id' => $costCenterId,
                    'partner_type' => Partner::class,
                    'partner_id' => $rec->partner_id,
                ];
            }

            $regDisc = round((float) $invoice->regular_discount_total, 2);
            $senDisc = round((float) $invoice->senior_pwd_discount_total, 2);
            $legacyDisc = round((float) $invoice->discount_amount, 2);

            if ($regDisc <= 0 && $senDisc <= 0 && $legacyDisc > 0) {
                if ($invoice->is_senior_pwd) {
                    $senDisc = $legacyDisc;
                } else {
                    $regDisc = $legacyDisc;
                }
            }

            if ($regDisc > 0) {
                $lines[] = [
                    'account_id' => $regularDiscountsAccount->id,
                    'debit' => $regDisc,
                    'credit' => 0,
                    'memo' => 'Sales discounts',
                    'cost_center_id' => $costCenterId,
                ];
            }

            if ($senDisc > 0) {
                $lines[] = [
                    'account_id' => $seniorDiscountsAccount->id,
                    'debit' => $senDisc,
                    'credit' => 0,
                    'memo' => 'Senior / PWD discount',
                    'cost_center_id' => $costCenterId,
                ];
            }

            foreach ($this->revenueSplit($invoice) as $code => $amount) {
                $account = match ($code) {
                    '4000' => $invoice->pricing_type === 'wholesale'
                        ? (Account::query()->where('code', '4005')->first() ?? $this->account('4000'))
                        : $this->account('4000'),
                    '4020' => Account::query()->where('code', '4020')->first() ?? $this->account('4000'),
                    default => $this->account($code),
                };

                $lines[] = [
                    'account_id' => $account->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'memo' => match ($code) {
                        '4010' => 'Service revenue '.$invoice->invoice_no,
                        '4020' => 'Sales, VAT-exempt '.$invoice->invoice_no,
                        default => 'Sales '.$invoice->invoice_no,
                    },
                    'cost_center_id' => $costCenterId,
                ];
            }

            if ((float) $invoice->vat_amount > 0) {
                $lines[] = [
                    'account_id' => $vatAccount->id,
                    'debit' => 0,
                    'credit' => (float) $invoice->vat_amount,
                    'memo' => 'Output VAT '.$invoice->invoice_no,
                    'cost_center_id' => $costCenterId,
                ];
            }

            // Only post if there are non-zero lines (e.g. a 100% No-Charge invoice has 0 revenue and 0 AR).
            $entry = null;
            if ($lines !== []) {
                $entry = $this->cash->journal([
                    'journal_id' => $journal->id,
                    'entry_date' => $invoice->invoice_date->toDateString(),
                    'reference' => $invoice->bir_si_or_no ?: $invoice->invoice_no,
                    'memo' => 'Invoice '.($invoice->bir_si_or_no ?: $invoice->invoice_no),
                    'source_system' => 'billing',
                    'source_type' => 'invoice',
                    'source_id' => $invoice->id,
                ], $lines, $userId);
            }

            $status = (float) $invoice->total_amount <= 0 ? 'paid' : 'confirmed';
            $invoice->update(['status' => $status, 'journal_entry_id' => $entry?->id]);

            foreach ($receivables as $rec) {
                if ((float) $rec->amount_billed > 0) {
                    $this->adjustPartnerBalance($rec->partner_id, (float) $rec->amount_billed);
                }
            }

            // Book Cost of Goods Sold (Section 3.5 & 8) for product lines that carry a unit cost.
            $this->postCostOfSales($invoice, $userId);

            // Option 1 write-back: reflect confirmed Sales Invoice back into optical-new (order + SI + is_sold stock).
            $this->opticalWriter->syncInvoice($invoice);

            return $invoice->fresh(['receivables.partner', 'lines']);
        });
    }

    /**
     * Record a collection against a single invoice (delegates to CollectionReceiptService while keeping the return
     * type InvoicePayment for backward compatibility).
     */
    public function collect(Invoice $invoice, array $payment, int $userId): InvoicePayment
    {
        $amountReceived = round((float) $payment['amount'], 2);
        $taxWithheld = round((float) ($payment['tax_withheld'] ?? 0), 2);
        $amountApplied = round($amountReceived + $taxWithheld, 2);

        $this->assertCollectible($invoice, $amountApplied);

        $partnerId = isset($payment['partner_id']) && $payment['partner_id']
            ? (int) $payment['partner_id']
            : (int) $invoice->partner_id;

        $receivableId = isset($payment['invoice_receivable_id']) && $payment['invoice_receivable_id']
            ? (int) $payment['invoice_receivable_id']
            : null;

        if ($receivableId) {
            $rec = InvoiceReceivable::query()->where('invoice_id', $invoice->id)->find($receivableId);
            if ($rec) {
                $partnerId = (int) $rec->partner_id;
            }
        }

        $receipt = $this->collections->create([
            'cost_center_id' => $payment['cost_center_id'] ?? $invoice->cost_center_id,
            'receipt_date' => $payment['paid_date'],
            'partner_id' => $partnerId,
            'payment_method' => $payment['payment_method'],
            'amount_received' => $amountReceived,
            'tax_withheld' => $taxWithheld,
            'bir_2307_received' => (bool) ($payment['bir_2307_received'] ?? false),
            'reference' => $payment['reference'] ?? ($invoice->bir_si_or_no ?: $invoice->invoice_no),
            'cheque_bank' => $payment['cheque_bank'] ?? null,
            'cheque_date' => $payment['cheque_date'] ?? null,
            'bank_account_id' => $payment['bank_account_id'] ?? null,
            'allocations' => [[
                'invoice_id' => $invoice->id,
                'invoice_receivable_id' => $receivableId,
                'amount_applied' => $amountApplied,
            ]],
        ], $userId);

        return $receipt->payments()->firstOrFail();
    }

    /**
     * Apply an open customer deposit to the invoice: Dr Customer Deposits (liability), Cr AR.
     */
    public function applyDeposit(Invoice $invoice, CustomerDeposit $deposit, float $amount, string $date, ?int $userId): InvoicePayment
    {
        $amount = round($amount, 2);
        $this->assertCollectible($invoice, $amount);

        if ($deposit->partner_id !== $invoice->partner_id) {
            throw ValidationException::withMessages(['customer_deposit_id' => 'The deposit belongs to a different customer.']);
        }
        if ($deposit->status !== 'open' || $amount > $deposit->remainingAmount() + 0.001) {
            throw ValidationException::withMessages([
                'amount' => 'Only '.number_format($deposit->remainingAmount(), 2).' remains on this deposit.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $deposit, $amount, $date, $userId) {
            $journal = Journal::query()->whereIn('code', ['GJ', 'CRJ'])->orderByRaw("code = 'GJ' desc")->firstOrFail();

            $entry = $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => $date,
                'reference' => $deposit->reference ?: 'DEP-'.$deposit->id,
                'memo' => 'Deposit applied to '.$invoice->invoice_no,
                'source_system' => 'billing',
                'source_type' => 'deposit_application',
                'source_id' => $deposit->id,
            ], [
                [
                    'account_id' => $this->account('2300')->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'memo' => 'Customer deposit applied',
                    'cost_center_id' => $invoice->cost_center_id,
                ],
                [
                    'account_id' => $this->account('1100')->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'memo' => 'AR clear',
                    'cost_center_id' => $invoice->cost_center_id,
                    'partner_type' => Partner::class,
                    'partner_id' => $invoice->partner_id,
                ],
            ], $userId);

            $record = InvoicePayment::query()->create([
                'invoice_id' => $invoice->id,
                'partner_id' => $invoice->partner_id,
                'paid_date' => $date,
                'amount' => $amount,
                'tax_withheld' => 0,
                'amount_applied' => $amount,
                'payment_method' => 'deposit',
                'reference' => $deposit->reference,
                'customer_deposit_id' => $deposit->id,
                'journal_entry_id' => $entry->id,
                'received_by' => $userId,
            ]);

            $applied = round((float) $deposit->applied_amount + $amount, 2);
            $deposit->update([
                'applied_amount' => $applied,
                'invoice_id' => $invoice->id,
                'status' => $applied >= (float) $deposit->amount - 0.001 ? 'applied' : 'open',
            ]);

            $this->applyToInvoice($invoice, $amount, $invoice->partner_id);

            return $record;
        });
    }

    /**
     * Compute a single line according to Section 3.3 & 3.5 of the PDF:
     *  - None:       VAT = price ÷ 1.12 × 12%. Net sales = price ÷ 1.12.
     *  - Regular:    Take the discount off the VAT-inclusive price. VAT and net sales are computed on reduced price.
     *                Gross sales = price ÷ 1.12; Sales discount (net of VAT) = gross_sales − net_sales.
     *  - Senior/PWD: Step 1: remove VAT (price ÷ 1.12). Step 2: take 20% off that amount. No VAT.
     *  - No charge:  100% discount. Amount due is zero.
     *
     * @return array{discount_type: string, vat_code: string, gross_sales: float, discount_amount: float, net_discount: float, net_sales: float, vat_amount: float, amount: float}
     */
    public function computeLine(array $line, float $vatRate = 0.12, bool $vatableEntity = true, bool $seniorHeader = false): array
    {
        $qty = (float) ($line['quantity'] ?? 1);
        $tagPrice = (float) ($line['unit_price'] ?? 0);
        $grossInclusive = round($qty * $tagPrice, 2);
        $discountType = $this->resolveLineDiscountType($line, $seniorHeader);

        if ($discountType === 'no_charge') {
            return [
                'discount_type' => 'no_charge',
                'vat_code' => 'vat_exempt',
                'gross_sales' => 0.0,
                'discount_amount' => $grossInclusive,
                'net_discount' => 0.0,
                'net_sales' => 0.0,
                'vat_amount' => 0.0,
                'amount' => 0.0,
            ];
        }

        if ($discountType === 'senior_pwd') {
            $vatExemptSales = round($grossInclusive / (1 + $vatRate), 2);
            $seniorDiscount = round($vatExemptSales * self::SENIOR_PWD_DISCOUNT_RATE, 2);
            $amountDue = round($vatExemptSales - $seniorDiscount, 2);

            return [
                'discount_type' => 'senior_pwd',
                'vat_code' => 'vat_exempt',
                'gross_sales' => $vatExemptSales,
                'discount_amount' => round($grossInclusive - $amountDue, 2),
                'net_discount' => $seniorDiscount,
                'net_sales' => $amountDue,
                'vat_amount' => 0.0,
                'amount' => $amountDue,
            ];
        }

        $rawDiscount = ! empty($line['discount_rate']) && (float) $line['discount_rate'] > 0
            ? round($grossInclusive * ((float) $line['discount_rate'] / 100), 2)
            : round((float) ($line['discount_amount'] ?? 0), 2);
        $rawDiscount = min($grossInclusive, max(0.0, $rawDiscount));
        $reducedPrice = round($grossInclusive - $rawDiscount, 2);

        if (! $vatableEntity) {
            return [
                'discount_type' => $rawDiscount > 0 ? 'regular' : 'none',
                'vat_code' => 'vat_exempt',
                'gross_sales' => $grossInclusive,
                'discount_amount' => $rawDiscount,
                'net_discount' => $rawDiscount,
                'net_sales' => $reducedPrice,
                'vat_amount' => 0.0,
                'amount' => $reducedPrice,
            ];
        }

        $grossSales = round($grossInclusive / (1 + $vatRate), 2);
        $netSales = round($reducedPrice / (1 + $vatRate), 2);
        $vat = round($reducedPrice - $netSales, 2);
        $netDiscount = round($grossSales - $netSales, 2);

        return [
            'discount_type' => $rawDiscount > 0 ? 'regular' : 'none',
            'vat_code' => 'vatable',
            'gross_sales' => $grossSales,
            'discount_amount' => $rawDiscount,
            'net_discount' => $netDiscount,
            'net_sales' => $netSales,
            'vat_amount' => $vat,
            'amount' => $reducedPrice,
        ];
    }

    /**
     * Summarize computed lines into invoice header totals.
     *
     * @param  list<array<string, mixed>>  $computedLines
     * @return array{subtotal: float, vatable_sales: float, vat_exempt_sales: float, discount_amount: float, regular_discount_total: float, senior_pwd_discount_total: float, vat_amount: float, total_amount: float}
     */
    public function summarizeComputedLines(array $computedLines): array
    {
        $subtotal = 0.0;
        $vatableSales = 0.0;
        $vatExemptSales = 0.0;
        $regularDiscount = 0.0;
        $seniorDiscount = 0.0;
        $vatAmount = 0.0;
        $totalAmount = 0.0;

        foreach ($computedLines as $line) {
            $subtotal += (float) $line['gross_sales'];
            if ($line['vat_code'] === 'vatable') {
                $vatableSales += (float) $line['net_sales'];
            } else {
                $vatExemptSales += (float) $line['gross_sales'];
            }

            if ($line['discount_type'] === 'senior_pwd') {
                $seniorDiscount += (float) $line['net_discount'];
            } elseif ($line['discount_type'] === 'regular') {
                $regularDiscount += (float) $line['net_discount'];
            }

            $vatAmount += (float) $line['vat_amount'];
            $totalAmount += (float) $line['amount'];
        }

        $totalDiscount = round($regularDiscount + $seniorDiscount, 2);

        return [
            'subtotal' => round($subtotal, 2),
            'vatable_sales' => round($vatableSales, 2),
            'vat_exempt_sales' => round($vatExemptSales, 2),
            'discount_amount' => $totalDiscount,
            'regular_discount_total' => round($regularDiscount, 2),
            'senior_pwd_discount_total' => round($seniorDiscount, 2),
            'vat_amount' => round($vatAmount, 2),
            'total_amount' => round($totalAmount, 2),
        ];
    }

    /**
     * Totals for VAT-inclusive prices (kept for external callers/tests).
     *
     * @return array{subtotal: float, discount_amount: float, vat_amount: float, total_amount: float}
     */
    public function computeTotals(array $lines, bool $vatExempt, bool $seniorPwd = false): array
    {
        $vatRate = (float) config('accounting.vat_rate', 0.12);
        $computed = array_map(fn (array $l) => $this->computeLine($l, $vatRate, ! $vatExempt, $seniorPwd), $lines);
        $summary = $this->summarizeComputedLines($computed);

        return [
            'subtotal' => $summary['subtotal'],
            'discount_amount' => $summary['discount_amount'],
            'vat_amount' => $summary['vat_amount'],
            'total_amount' => $summary['total_amount'],
        ];
    }

    public function methodLabel(string $method): string
    {
        return $this->collections->methodLabel($method);
    }

    protected function resolveLineDiscountType(array $line, bool $seniorHeader = false): string
    {
        if (! empty($line['discount_type']) && in_array($line['discount_type'], self::DISCOUNT_TYPES, true)) {
            return (string) $line['discount_type'];
        }

        if ($seniorHeader) {
            return 'senior_pwd';
        }

        $disc = (float) ($line['discount_amount'] ?? 0) + (float) ($line['discount_rate'] ?? 0);

        return $disc > 0 ? 'regular' : 'none';
    }

    /**
     * Validate and normalize who pays the invoice (Section 3.4):
     * Patient share + Payer share(s) must equal Total due.
     *
     * @return list<array{partner_id: int, role: 'patient'|'payer', amount: float}>
     */
    protected function resolveReceivableShares(array $data, int $patientPartnerId, float $totalDue): array
    {
        $payersInput = array_values(array_filter(
            $data['payers'] ?? [],
            fn (array $p) => ! empty($p['partner_id']) && round((float) ($p['amount'] ?? 0), 2) > 0
        ));

        $payerSum = round(array_sum(array_map(fn (array $p) => round((float) $p['amount'], 2), $payersInput)), 2);

        $hasExplicitPatientShare = array_key_exists('patient_share', $data) && $data['patient_share'] !== null && $data['patient_share'] !== '';
        $patientShare = $hasExplicitPatientShare
            ? round((float) $data['patient_share'], 2)
            : round(max(0.0, $totalDue - $payerSum), 2);

        if ($patientShare < -0.004 || abs(($patientShare + $payerSum) - $totalDue) >= 0.01) {
            throw ValidationException::withMessages([
                'patient_share' => 'Patient share ('.number_format($patientShare, 2).') + payer share ('.number_format($payerSum, 2).') must equal the total due ('.number_format($totalDue, 2).').',
            ]);
        }

        $shares = [];
        if ($patientShare > 0 || $payersInput === []) {
            $shares[] = [
                'partner_id' => $patientPartnerId,
                'role' => 'patient',
                'amount' => $patientShare,
            ];
        }

        foreach ($payersInput as $payer) {
            $shares[] = [
                'partner_id' => (int) $payer['partner_id'],
                'role' => 'payer',
                'amount' => round((float) $payer['amount'], 2),
            ];
        }

        return $shares;
    }

    /**
     * Gross revenue (subtotal) split between Sales Revenue (4000), Service Revenue (4010), and VAT-Exempt Sales (4020).
     *
     * @return array<string, float>
     */
    protected function revenueSplit(Invoice $invoice): array
    {
        $hasLineGrossSales = $invoice->lines->sum(fn (InvoiceLine $l) => (float) $l->gross_sales) > 0;

        if ($hasLineGrossSales) {
            $buckets = ['4000' => 0.0, '4010' => 0.0, '4020' => 0.0];
            foreach ($invoice->lines as $line) {
                $gross = round((float) $line->gross_sales, 2);
                if ($gross <= 0) {
                    continue;
                }
                if ($line->vat_code === 'vat_exempt') {
                    $buckets['4020'] = round($buckets['4020'] + $gross, 2);
                } elseif (in_array($line->line_type, self::SERVICE_LINE_TYPES, true)) {
                    $buckets['4010'] = round($buckets['4010'] + $gross, 2);
                } else {
                    $buckets['4000'] = round($buckets['4000'] + $gross, 2);
                }
            }

            return array_filter($buckets, fn (float $amount) => $amount > 0);
        }

        // Legacy fallback when lines did not store gross_sales
        $subtotal = (float) $invoice->subtotal;
        if ($invoice->is_senior_pwd) {
            return $subtotal > 0 ? ['4020' => round($subtotal, 2)] : [];
        }

        $gross = (float) $invoice->lines->sum(fn (InvoiceLine $l) => (float) $l->quantity * (float) $l->unit_price);
        $service = (float) $invoice->lines
            ->filter(fn (InvoiceLine $l) => in_array($l->line_type, self::SERVICE_LINE_TYPES, true))
            ->sum(fn (InvoiceLine $l) => (float) $l->quantity * (float) $l->unit_price);

        $serviceShare = $gross > 0 ? round($subtotal * $service / $gross, 2) : 0.0;

        return array_filter([
            '4000' => round($subtotal - $serviceShare, 2),
            '4010' => $serviceShare,
        ], fn (float $amount) => $amount > 0);
    }

    /**
     * Highest regular discount percentage exceeding the configured approval threshold, or null if within limit.
     */
    public function exceedsRegularDiscountThreshold(Invoice $invoice): ?float
    {
        $invoice->loadMissing('lines');
        $threshold = app(SystemSettings::class)->regularDiscountApprovalThresholdPct();
        $maxExceeded = null;

        foreach ($invoice->lines as $line) {
            if ($line->discount_type !== 'regular') {
                continue;
            }
            $grossInclusive = round((float) $line->quantity * (float) $line->unit_price, 2);
            if ($grossInclusive <= 0) {
                continue;
            }
            $pct = $line->discount_rate !== null && (float) $line->discount_rate > 0
                ? round((float) $line->discount_rate, 2)
                : round(((float) $line->discount_amount / $grossInclusive) * 100, 2);

            if ($pct > $threshold + 0.001) {
                $maxExceeded = max($maxExceeded ?? 0.0, $pct);
            }
        }

        return $maxExceeded;
    }

    /**
     * @param  list<array<string, mixed>>  $computedLines
     */
    protected function linesExceedDiscountThreshold(array $computedLines): ?float
    {
        $threshold = app(SystemSettings::class)->regularDiscountApprovalThresholdPct();
        $maxExceeded = null;

        foreach ($computedLines as $line) {
            if (($line['discount_type'] ?? 'none') !== 'regular') {
                continue;
            }
            $grossInclusive = round((float) ($line['quantity'] ?? 1) * (float) ($line['unit_price'] ?? 0), 2);
            if ($grossInclusive <= 0) {
                continue;
            }
            $pct = ! empty($line['discount_rate']) && (float) $line['discount_rate'] > 0
                ? round((float) $line['discount_rate'], 2)
                : round(((float) ($line['discount_amount'] ?? 0) / $grossInclusive) * 100, 2);

            if ($pct > $threshold + 0.001) {
                $maxExceeded = max($maxExceeded ?? 0.0, $pct);
            }
        }

        return $maxExceeded;
    }

    /**
     * Post Cost of Goods Sold (Dr 5000, Cr 1200) for product lines that carry a unit cost.
     * Section 3.3: No-charge lines are recorded at zero; Accounting posts their cost via a manual journal entry.
     */
    protected function postCostOfSales(Invoice $invoice, int $userId): void
    {
        $productLines = $invoice->lines->filter(
            fn (InvoiceLine $l) => $l->line_type === 'product'
                && $l->discount_type !== 'no_charge'
                && (float) $l->unit_cost > 0
                && (float) $l->quantity > 0
        );

        if ($productLines->isEmpty()) {
            return;
        }

        $cogsAccount = Account::query()->where('code', '5000')->first();
        $invAccount = Account::query()->where('code', '1200')->first();
        $journal = Journal::query()->where('code', 'GJ')->first();
        if (! $cogsAccount || ! $invAccount || ! $journal) {
            return;
        }

        $totalCost = 0.0;
        $movements = [];
        foreach ($productLines as $line) {
            $lineCost = round((float) $line->quantity * (float) $line->unit_cost, 2);
            if ($lineCost <= 0) {
                continue;
            }
            $totalCost = round($totalCost + $lineCost, 2);

            $movements[] = InventoryMovement::query()->create([
                'inventory_item_id' => $line->inventory_item_id,
                'movement_reference' => $invoice->bir_si_or_no ?: $invoice->invoice_no,
                'movement_type' => 'sales_issue',
                'quantity' => -(float) $line->quantity,
                'unit_cost' => (float) $line->unit_cost,
                'total_cost' => $lineCost,
                'accounting_link_type' => 'cogs',
                'review_status' => 'matched',
                'source_system' => 'billing',
                'source_ref' => 'invoice:'.$invoice->id.':line:'.$line->line_no,
                'description' => mb_substr($line->description, 0, 250),
                'occurred_on' => $invoice->invoice_date->toDateString(),
            ]);
        }

        if ($totalCost <= 0) {
            return;
        }

        $entry = $this->cash->journal([
            'journal_id' => $journal->id,
            'entry_date' => $invoice->invoice_date->toDateString(),
            'reference' => $invoice->bir_si_or_no ?: $invoice->invoice_no,
            'memo' => 'Cost of goods sold — Invoice '.($invoice->bir_si_or_no ?: $invoice->invoice_no),
            'source_system' => 'billing',
            'source_type' => 'invoice_cogs',
            'source_id' => $invoice->id,
        ], [
            [
                'account_id' => $cogsAccount->id,
                'debit' => $totalCost,
                'credit' => 0,
                'memo' => 'Cost of goods sold',
                'cost_center_id' => $invoice->cost_center_id,
            ],
            [
                'account_id' => $invAccount->id,
                'debit' => 0,
                'credit' => $totalCost,
                'memo' => 'Inventory released',
                'cost_center_id' => $invoice->cost_center_id,
            ],
        ], $userId);

        foreach ($movements as $movement) {
            $movement->update(['journal_entry_id' => $entry->id]);
        }
    }

    protected function assertCollectible(Invoice $invoice, float $amount): void
    {
        if (! in_array($invoice->status, ['confirmed', 'partially_paid'], true)) {
            throw ValidationException::withMessages(['amount' => 'Confirm the invoice before recording payments.']);
        }
        if ($amount <= 0 || $amount > (float) $invoice->balance_due + 0.001) {
            throw ValidationException::withMessages([
                'amount' => 'Amount must be between 0.01 and the balance due ('.number_format((float) $invoice->balance_due, 2).').',
            ]);
        }
    }

    /**
     * Record a settlement that is journalized elsewhere (e.g. a related entity that collected the money): update
     * the invoice's paid amount, balance and status and the customer's open balance.
     */
    public function recordSettlement(Invoice $invoice, float $amount): void
    {
        $this->applyToInvoice($invoice, round($amount, 2), $invoice->partner_id);
    }

    protected function applyToInvoice(Invoice $invoice, float $amount, ?int $partnerId = null): void
    {
        $paid = round((float) $invoice->amount_paid + $amount, 2);
        $balance = round(max(0, (float) $invoice->total_amount - $paid), 2);

        $invoice->update([
            'amount_paid' => $paid,
            'balance_due' => $balance,
            'status' => $balance <= 0.004 ? 'paid' : 'partially_paid',
        ]);

        $receivable = InvoiceReceivable::query()
            ->where('invoice_id', $invoice->id)
            ->when($partnerId, fn ($q) => $q->where('partner_id', $partnerId))
            ->whereIn('status', ['open', 'partially_paid'])
            ->first();

        if ($receivable) {
            $recPaid = round((float) $receivable->amount_paid + $amount, 2);
            $recBal = round(max(0, (float) $receivable->amount_billed - $recPaid), 2);
            $receivable->update([
                'amount_paid' => $recPaid,
                'balance_due' => $recBal,
                'status' => $recBal <= 0.004 ? 'paid' : 'partially_paid',
            ]);
        }

        $this->adjustPartnerBalance($partnerId ?? $invoice->partner_id, -$amount);
    }

    protected function account(string $code): Account
    {
        $account = Account::query()->where('code', $code)->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'invoice' => "Account {$code} is missing from this entity's chart of accounts.",
            ]);
        }

        return $account;
    }

    protected function adjustPartnerBalance(int $partnerId, float $delta): void
    {
        $balance = PartnerBalance::query()->firstOrCreate(['partner_id' => $partnerId], ['balance' => 0]);
        $balance->update(['balance' => round((float) $balance->balance + $delta, 2)]);
    }
}
