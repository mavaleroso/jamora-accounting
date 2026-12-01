<?php

namespace App\Services\Billing;

use App\Models\Account;
use App\Models\CollectionReceipt;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceReceivable;
use App\Models\Journal;
use App\Models\Partner;
use App\Models\PartnerBalance;
use App\Services\Accounting\CashMovementService;
use App\Services\Optical\OpticalInvoiceWriter;
use App\Support\EntityContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Section 4 & 5 of the JAM Accounting System specification:
 *  - Every payment is a Collection Receipt applied to one or more open invoices (or receivable shares).
 *  - Amount received + Tax withheld (BIR 2307) = Amount applied.
 *  - Modes route to holding accounts (Cash on hand, Cheques on hand, Post-dated cheques on hand, Card clearing,
 *    GCash clearing) or directly to the Bank account (for Bank transfer).
 *  - Post-dated cheques move from Post-dated cheques on hand (1016) to Cheques on hand (1015) on the cheque date.
 */
class CollectionReceiptService
{
    public function __construct(
        protected CashMovementService $cash,
        protected OpticalInvoiceWriter $opticalWriter,
    ) {}

    /**
     * Record a collection receipt against one or more invoices / receivable shares.
     *
     * @param  array{
     *     cost_center_id?: int|null,
     *     receipt_no?: string|null,
     *     receipt_date: string,
     *     partner_id: int,
     *     payment_method: string,
     *     amount_received: float|string,
     *     tax_withheld?: float|string|null,
     *     bir_2307_received?: bool,
     *     reference?: string|null,
     *     cheque_bank?: string|null,
     *     cheque_date?: string|null,
     *     bank_account_id?: int|null,
     *     notes?: string|null,
     *     allocations: list<array{invoice_id: int, invoice_receivable_id?: int|null, amount_applied: float|string}>
     * }  $data
     */
    public function create(array $data, ?int $userId = null): CollectionReceipt
    {
        $method = $this->normalizeMethod((string) $data['payment_method']);
        $amountReceived = round((float) $data['amount_received'], 2);
        $taxWithheld = round((float) ($data['tax_withheld'] ?? 0), 2);
        $totalApplied = round($amountReceived + $taxWithheld, 2);

        if ($amountReceived <= 0 && $taxWithheld <= 0) {
            throw ValidationException::withMessages(['amount_received' => 'Enter the amount received.']);
        }
        if ($taxWithheld < 0) {
            throw ValidationException::withMessages(['tax_withheld' => 'Tax withheld cannot be negative.']);
        }

        $allocations = array_values(array_filter(
            $data['allocations'] ?? [],
            fn (array $a) => round((float) ($a['amount_applied'] ?? 0), 2) > 0
        ));

        if ($allocations === []) {
            throw ValidationException::withMessages(['allocations' => 'Select at least one open invoice and enter the amount applied.']);
        }

        $sumAllocations = round(array_sum(array_map(fn (array $a) => round((float) $a['amount_applied'], 2), $allocations)), 2);
        if (abs($sumAllocations - $totalApplied) >= 0.01) {
            throw ValidationException::withMessages([
                'amount_received' => 'Amount received ('.number_format($amountReceived, 2).') + tax withheld ('.number_format($taxWithheld, 2).') must equal the total applied to invoices ('.number_format($sumAllocations, 2).').',
            ]);
        }

        if ($method !== 'cash' && empty(trim((string) ($data['reference'] ?? '')))) {
            throw ValidationException::withMessages(['reference' => 'Reference number (cheque no., card approval, GCash or transfer ref) is required for non-cash collections.']);
        }

        if (in_array($method, ['cheque', 'pdc'], true) && empty($data['cheque_date'])) {
            $data['cheque_date'] = $data['receipt_date'];
        }

        $bank = $this->cash->bankAccountFor(isset($data['bank_account_id']) && $data['bank_account_id'] ? (int) $data['bank_account_id'] : null);
        if ($this->cash->requiresBank($method) && ! $bank) {
            throw ValidationException::withMessages(['bank_account_id' => 'Select the bank account this bank transfer was credited to.']);
        }

        return DB::transaction(function () use ($data, $method, $amountReceived, $taxWithheld, $totalApplied, $allocations, $bank, $userId) {
            $partnerId = (int) $data['partner_id'];
            $costCenterId = isset($data['cost_center_id']) && $data['cost_center_id'] ? (int) $data['cost_center_id'] : null;
            $receiptNo = filled($data['receipt_no'] ?? null) ? trim((string) $data['receipt_no']) : $this->nextReceiptNo();

            // Validate each invoice / receivable allocation first.
            $resolvedAllocations = [];
            foreach ($allocations as $index => $alloc) {
                $applied = round((float) $alloc['amount_applied'], 2);
                $invoice = Invoice::query()->findOrFail((int) $alloc['invoice_id']);

                if (! in_array($invoice->status, ['confirmed', 'partially_paid'], true)) {
                    throw ValidationException::withMessages(["allocations.{$index}.amount_applied" => "Invoice {$invoice->invoice_no} must be confirmed before collecting payment."]);
                }

                $receivable = null;
                if (! empty($alloc['invoice_receivable_id'])) {
                    $receivable = InvoiceReceivable::query()
                        ->where('invoice_id', $invoice->id)
                        ->findOrFail((int) $alloc['invoice_receivable_id']);
                } else {
                    $receivable = InvoiceReceivable::query()
                        ->where('invoice_id', $invoice->id)
                        ->where('partner_id', $partnerId)
                        ->whereIn('status', ['open', 'partially_paid'])
                        ->first()
                        ?? InvoiceReceivable::query()
                            ->where('invoice_id', $invoice->id)
                            ->whereIn('status', ['open', 'partially_paid'])
                            ->first();
                }

                $maxCollectible = $receivable ? (float) $receivable->balance_due : (float) $invoice->balance_due;
                if ($applied > $maxCollectible + 0.009) {
                    throw ValidationException::withMessages([
                        "allocations.{$index}.amount_applied" => "Amount applied to {$invoice->invoice_no} (".number_format($applied, 2).') exceeds its open balance ('.number_format($maxCollectible, 2).').',
                    ]);
                }

                if (! $costCenterId && $invoice->cost_center_id) {
                    $costCenterId = (int) $invoice->cost_center_id;
                }

                $resolvedAllocations[] = [
                    'invoice' => $invoice,
                    'receivable' => $receivable,
                    'applied' => $applied,
                ];
            }

            $cashAccount = $this->cash->cashAccountFor($method, $bank);
            $arAccount = $this->account('1100');
            $journal = Journal::query()->where('code', 'CRJ')->firstOrFail();

            $invoiceNos = implode(', ', array_map(fn (array $r) => $r['invoice']->bir_si_or_no ?: $r['invoice']->invoice_no, $resolvedAllocations));
            $memo = "Collection {$receiptNo} — {$invoiceNos} (".$this->methodLabel($method).')';

            $journalLines = [];
            if ($amountReceived > 0) {
                $journalLines[] = [
                    'account_id' => $cashAccount->id,
                    'debit' => $amountReceived,
                    'credit' => 0,
                    'memo' => 'Collection received ('.$this->methodLabel($method).')',
                    'cost_center_id' => $costCenterId,
                ];
            }
            if ($taxWithheld > 0) {
                $cwtAccount = $this->account('1310');
                $journalLines[] = [
                    'account_id' => $cwtAccount->id,
                    'debit' => $taxWithheld,
                    'credit' => 0,
                    'memo' => 'Creditable withholding tax (BIR 2307) — '.$receiptNo,
                    'cost_center_id' => $costCenterId,
                    'partner_type' => Partner::class,
                    'partner_id' => $partnerId,
                ];
            }
            $journalLines[] = [
                'account_id' => $arAccount->id,
                'debit' => 0,
                'credit' => $totalApplied,
                'memo' => 'AR collection '.$invoiceNos,
                'cost_center_id' => $costCenterId,
                'partner_type' => Partner::class,
                'partner_id' => $partnerId,
            ];

            $chequeStatus = match ($method) {
                'cheque', 'pdc' => 'on_hand',
                default => null,
            };

            $receipt = CollectionReceipt::query()->create([
                'cost_center_id' => $costCenterId,
                'receipt_no' => $receiptNo,
                'receipt_date' => $data['receipt_date'],
                'partner_id' => $partnerId,
                'payment_method' => $method,
                'amount_received' => $amountReceived,
                'tax_withheld' => $taxWithheld,
                'bir_2307_received' => (bool) ($data['bir_2307_received'] ?? false),
                'amount_applied' => $totalApplied,
                'reference' => $data['reference'] ?? null,
                'cheque_bank' => $data['cheque_bank'] ?? null,
                'cheque_date' => $data['cheque_date'] ?? null,
                'cheque_status' => $chequeStatus,
                'bank_account_id' => in_array($method, ['bank_transfer', 'check'], true) ? $bank?->id : null,
                'status' => 'posted',
                'received_by' => $userId,
                'notes' => $data['notes'] ?? null,
            ]);

            $entry = $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => $data['receipt_date'],
                'reference' => ($data['reference'] ?? null) ?: $receiptNo,
                'memo' => $memo,
                'source_system' => 'billing',
                'source_type' => 'collection_receipt',
                'source_id' => $receipt->id,
            ], $journalLines, $userId);

            $receipt->update(['journal_entry_id' => $entry->id]);

            if (in_array($method, ['bank_transfer', 'check'], true) && $bank) {
                $this->cash->recordBankLine($bank, [
                    'txn_date' => $data['receipt_date'],
                    'description' => $memo,
                    'amount' => $amountReceived,
                    'direction' => 'in',
                    'reference' => ($data['reference'] ?? null) ?: $receiptNo,
                    'source_type' => $method === 'check' ? 'invoice_payment' : 'collection_receipt',
                    'source_id' => $receipt->id,
                    'journal_entry_id' => $entry->id,
                ]);
            }

            // Apply to each invoice and receivable share, prorating cash vs tax withheld across lines.
            $remainingCash = $amountReceived;
            $remainingTax = $taxWithheld;
            $lastIdx = count($resolvedAllocations) - 1;

            foreach ($resolvedAllocations as $idx => $item) {
                /** @var Invoice $invoice */
                $invoice = $item['invoice'];
                /** @var InvoiceReceivable|null $receivable */
                $receivable = $item['receivable'];
                $applied = $item['applied'];

                if ($idx === $lastIdx) {
                    $lineCash = $remainingCash;
                    $lineTax = $remainingTax;
                } else {
                    $ratio = $totalApplied > 0 ? $applied / $totalApplied : 1.0;
                    $lineTax = round($taxWithheld * $ratio, 2);
                    $lineCash = round($applied - $lineTax, 2);
                    $remainingCash = round($remainingCash - $lineCash, 2);
                    $remainingTax = round($remainingTax - $lineTax, 2);
                }

                InvoicePayment::query()->create([
                    'invoice_id' => $invoice->id,
                    'collection_receipt_id' => $receipt->id,
                    'invoice_receivable_id' => $receivable?->id,
                    'partner_id' => $partnerId,
                    'paid_date' => $data['receipt_date'],
                    'amount' => $applied, // total applied to the invoice so sum(payments.amount) matches amount_paid
                    'tax_withheld' => $lineTax,
                    'amount_applied' => $applied,
                    'payment_method' => $method,
                    'reference' => ($data['reference'] ?? null) ?: $receiptNo,
                    'bank_account_id' => in_array($method, ['bank_transfer', 'check'], true) ? $bank?->id : null,
                    'journal_entry_id' => $entry->id,
                    'received_by' => $userId,
                ]);

                if ($receivable) {
                    $recPaid = round((float) $receivable->amount_paid + $applied, 2);
                    $recBal = round(max(0, (float) $receivable->amount_billed - $recPaid), 2);
                    $receivable->update([
                        'amount_paid' => $recPaid,
                        'balance_due' => $recBal,
                        'status' => $recBal <= 0.004 ? 'paid' : 'partially_paid',
                    ]);
                }

                $invPaid = round((float) $invoice->amount_paid + $applied, 2);
                $invBal = round(max(0, (float) $invoice->total_amount - $invPaid), 2);
                $invoice->update([
                    'amount_paid' => $invPaid,
                    'balance_due' => $invBal,
                    'status' => $invBal <= 0.004 ? 'paid' : 'partially_paid',
                ]);

                $this->opticalWriter->syncPaymentStatus($invoice);

                $this->adjustPartnerBalance($receivable ? $receivable->partner_id : $invoice->partner_id, -$applied);
            }

            return $receipt->fresh(['partner', 'costCenter', 'payments.invoice', 'journalEntry']);
        });
    }

    /**
     * Section 5: Move a matured Post-Dated Cheque from Post-Dated Cheques on Hand (1016) to Cheques on Hand (1015).
     */
    public function maturePdc(CollectionReceipt $receipt, ?string $date = null, ?int $userId = null): CollectionReceipt
    {
        if ($receipt->payment_method !== 'pdc' || $receipt->cheque_status !== 'on_hand') {
            throw ValidationException::withMessages(['receipt' => 'Only post-dated cheques currently on hand can be moved to Cheques on Hand.']);
        }

        $maturityDate = $date ?: ($receipt->cheque_date?->toDateString() ?? Carbon::now('Asia/Manila')->toDateString());

        return DB::transaction(function () use ($receipt, $maturityDate, $userId) {
            $chequesOnHand = $this->account('1015');
            $pdcOnHand = $this->account('1016');
            $journal = Journal::query()->where('code', 'GJ')->firstOrFail();
            $amount = round((float) $receipt->amount_received, 2);
            $memo = "PDC matured to Cheques on Hand — Cheque #{$receipt->reference} ({$receipt->cheque_bank})";

            $entry = $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => $maturityDate,
                'reference' => $receipt->reference ?: $receipt->receipt_no,
                'memo' => $memo,
                'source_system' => 'billing',
                'source_type' => 'pdc_maturity',
                'source_id' => $receipt->id,
            ], [
                [
                    'account_id' => $chequesOnHand->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'memo' => $memo,
                    'cost_center_id' => $receipt->cost_center_id,
                ],
                [
                    'account_id' => $pdcOnHand->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'memo' => $memo,
                    'cost_center_id' => $receipt->cost_center_id,
                ],
            ], $userId);

            $receipt->update([
                'cheque_status' => 'matured',
                'matured_journal_entry_id' => $entry->id,
            ]);

            return $receipt->fresh();
        });
    }

    public function nextReceiptNo(): string
    {
        $prefix = 'CR-'.Carbon::now('Asia/Manila')->format('Ym').'-';
        $last = CollectionReceipt::query()
            ->where('receipt_no', 'like', $prefix.'%')
            ->orderByDesc('receipt_no')
            ->value('receipt_no');
        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function normalizeMethod(string $method): string
    {
        return match ($method) {
            'e_wallet' => 'gcash',
            default => $method,
        };
    }

    public function methodLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'Cash',
            'cheque', 'check' => 'Cheque',
            'pdc' => 'Post-dated cheque',
            'card' => 'Card',
            'gcash', 'e_wallet' => 'GCash',
            'bank_transfer' => 'Bank transfer',
            default => ucfirst($method),
        };
    }

    protected function account(string $code): Account
    {
        $account = Account::query()->where('code', $code)->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'account' => "Account {$code} is missing from this entity's chart of accounts.",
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
