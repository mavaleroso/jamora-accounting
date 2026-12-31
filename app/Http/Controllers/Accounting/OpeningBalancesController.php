<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\CollectionReceipt;
use App\Models\CostCenter;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceReceivable;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Partner;
use App\Models\PartnerBalance;
use App\Services\Accounting\CashMovementService;
use App\Services\Optical\OpticalStock;
use App\Support\ChartOfAccounts;
use App\Support\EntityContext;
use App\Support\WorkbookChart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Section 7 of the JAM Accounting System specification:
 *  - Past transactions are not migrated. At go-live Accounting enters the balance of each account as of Dec 31, 2026.
 *  - Receivables: one line per unpaid invoice or slip, per customer or payer.
 *  - Cheques and post-dated cheques on hand: one line per cheque.
 *  - Card and GCash clearing: one line per uncredited batch.
 *  - Bank accounts: reconciled balance per account.
 *  - Inventory: comes from the inventory system (authenticated API).
 *  - All other accounts: one balance per account.
 */
class OpeningBalancesController extends Controller
{
    private const DETAILED = ['1015', '1022', '1021', '1020', '1100', '1200', '1201', '1202', '1203', '1204', '1209', '3300'];

    public const CUTOFF_DATE = '2026-12-31';

    public function __construct(
        protected CashMovementService $cash,
        protected OpticalStock $opticalStock,
    ) {}

    public function index(EntityContext $entityContext): Response
    {
        $openingReceivables = Invoice::query()
            ->with(['partner:id,code,name,type', 'costCenter:id,code,name', 'receivables.partner:id,code,name'])
            ->where('is_opening_balance', true)
            ->orderByDesc('id')
            ->get();

        $openingCheques = CollectionReceipt::query()
            ->with(['partner:id,code,name', 'costCenter:id,code,name'])
            ->where('is_opening_balance', true)
            ->orderByDesc('id')
            ->get();

        $openingEntries = JournalEntry::query()
            ->with('lines.account:id,code,name')
            ->whereIn('source_type', ['opening_receivable', 'opening_cheque', 'opening_clearing', 'opening_bank', 'opening_inventory', 'opening_account'])
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $currentEntity = $entityContext->current();
        $productEntityCode = (string) config('optical.product_entity', 'JAM_OPTICUS');
        $isProductEntity = $currentEntity?->code === $productEntityCode;

        $openingInventoryEntry = JournalEntry::query()
            ->where('source_type', 'opening_inventory')
            ->where('status', '!=', 'void')
            ->latest('id')
            ->first(['id', 'entry_no', 'entry_date', 'status', 'total_debit']);

        $stockValue = null;
        if ($isProductEntity && $this->opticalStock->isConfigured()) {
            try {
                $stockValue = $this->opticalStock->summary();
            } catch (\Throwable) {
                $stockValue = null;
            }
        }

        return Inertia::render('accounting/opening-balances/page', [
            'cutoffDate' => self::CUTOFF_DATE,
            'entityName' => $currentEntity?->name,
            'isProductEntity' => $isProductEntity,
            'productEntityCode' => $productEntityCode,
            'openingInventoryEntry' => $openingInventoryEntry,
            'costCenters' => CostCenter::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'partners' => Partner::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']),
            'bankAccounts' => BankAccount::query()->active()->orderBy('code')->get(['id', 'code', 'name', 'bank_name']),
            'accounts' => Account::query()
                ->where('is_postable', true)
                ->where('is_active', true)
                ->whereNotIn('code', self::DETAILED)
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            'openingReceivables' => $openingReceivables,
            'openingCheques' => $openingCheques,
            'openingEntries' => $openingEntries,
            'inventoryStock' => $stockValue,
        ]);
    }

    public function storeReceivable(Request $request): RedirectResponse
    {
        $entityId = app(EntityContext::class)->id();
        $data = $request->validate([
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'role' => ['required', 'in:patient,payer'],
            'invoice_no' => ['required', 'string', 'max:100', Rule::unique('invoices', 'invoice_no')->where('entity_id', $entityId)],
            'job_slip_no' => ['nullable', 'string', 'max:100'],
            'invoice_date' => ['required', 'date', 'before_or_equal:'.self::CUTOFF_DATE],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = round((float) $data['amount'], 2);
        $userId = (int) $request->user()->id;

        DB::transaction(function () use ($data, $amount, $userId) {
            $ar = $this->account('1100');
            $obe = $this->account('3300');
            $journal = Journal::query()->where('code', 'GJ')->firstOrFail();

            $invoice = Invoice::query()->create([
                'cost_center_id' => $data['cost_center_id'] ?? null,
                'partner_id' => $data['partner_id'],
                'invoice_no' => $data['invoice_no'],
                'bir_si_or_no' => $data['invoice_no'],
                'job_slip_no' => $data['job_slip_no'] ?? null,
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['invoice_date'],
                'pricing_type' => 'retail',
                'status' => 'confirmed',
                'subtotal' => $amount,
                'total_amount' => $amount,
                'amount_paid' => 0,
                'balance_due' => $amount,
                'is_opening_balance' => true,
                'source_system' => 'opening_balance',
                'notes' => trim('Opening balance receivable as of '.self::CUTOFF_DATE.(! empty($data['notes']) ? ' — '.$data['notes'] : '')),
                'created_by' => $userId,
            ]);

            InvoiceLine::query()->create([
                'invoice_id' => $invoice->id,
                'line_no' => 1,
                'line_type' => 'product',
                'description' => 'Opening balance unpaid invoice/slip '.$data['invoice_no'],
                'quantity' => 1,
                'unit_price' => $amount,
                'discount_type' => 'none',
                'vat_code' => 'vat_exempt',
                'gross_sales' => $amount,
                'net_sales' => $amount,
                'amount' => $amount,
            ]);

            InvoiceReceivable::query()->create([
                'invoice_id' => $invoice->id,
                'partner_id' => $data['partner_id'],
                'role' => $data['role'],
                'amount_billed' => $amount,
                'amount_paid' => 0,
                'balance_due' => $amount,
                'status' => 'open',
            ]);

            $entry = $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => self::CUTOFF_DATE,
                'reference' => $data['invoice_no'],
                'memo' => 'Opening receivable — '.$data['invoice_no'],
                'source_system' => 'opening_balance',
                'source_type' => 'opening_receivable',
                'source_id' => $invoice->id,
            ], [
                [
                    'account_id' => $ar->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'memo' => 'Opening receivable '.$data['invoice_no'],
                    'cost_center_id' => $data['cost_center_id'] ?? null,
                    'partner_type' => Partner::class,
                    'partner_id' => $data['partner_id'],
                ],
                [
                    'account_id' => $obe->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'memo' => 'Opening balance equity',
                    'cost_center_id' => $data['cost_center_id'] ?? null,
                ],
            ], $userId);

            $invoice->update(['journal_entry_id' => $entry->id]);

            $balance = PartnerBalance::query()->firstOrCreate(['partner_id' => $data['partner_id']], ['balance' => 0]);
            $balance->update(['balance' => round((float) $balance->balance + $amount, 2)]);
        });

        return back()->with('status', 'Opening receivable '.$data['invoice_no'].' (₱'.number_format($amount, 2).') recorded.');
    }

    public function storeCheque(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'payment_method' => ['required', 'in:cheque,pdc'],
            'reference' => ['required', 'string', 'max:120'],
            'cheque_bank' => ['required', 'string', 'max:120'],
            'cheque_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        $amount = round((float) $data['amount'], 2);
        $userId = (int) $request->user()->id;

        DB::transaction(function () use ($data, $amount, $userId) {
            $holdingCode = $data['payment_method'] === 'pdc' ? '1022' : '1015';
            $holdingAccount = $this->account($holdingCode);
            $obe = $this->account('3300');
            $journal = Journal::query()->where('code', 'GJ')->firstOrFail();
            $receiptNo = 'OB-CHQ-'.$data['reference'];

            $receipt = CollectionReceipt::query()->create([
                'cost_center_id' => $data['cost_center_id'] ?? null,
                'receipt_no' => $receiptNo.'-'.uniqid(),
                'receipt_date' => self::CUTOFF_DATE,
                'partner_id' => $data['partner_id'],
                'payment_method' => $data['payment_method'],
                'amount_received' => $amount,
                'tax_withheld' => 0,
                'amount_applied' => $amount,
                'reference' => $data['reference'],
                'cheque_bank' => $data['cheque_bank'],
                'cheque_date' => $data['cheque_date'],
                'cheque_status' => 'on_hand',
                'is_opening_balance' => true,
                'status' => 'posted',
                'received_by' => $userId,
                'notes' => 'Opening cheque on hand as of '.self::CUTOFF_DATE,
            ]);

            $memo = 'Opening '.($data['payment_method'] === 'pdc' ? 'PDC' : 'cheque')." #{$data['reference']} ({$data['cheque_bank']})";
            $entry = $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => self::CUTOFF_DATE,
                'reference' => $data['reference'],
                'memo' => $memo,
                'source_system' => 'opening_balance',
                'source_type' => 'opening_cheque',
                'source_id' => $receipt->id,
            ], [
                ['account_id' => $holdingAccount->id, 'debit' => $amount, 'credit' => 0, 'memo' => $memo, 'cost_center_id' => $data['cost_center_id'] ?? null],
                ['account_id' => $obe->id, 'debit' => 0, 'credit' => $amount, 'memo' => 'Opening balance equity', 'cost_center_id' => $data['cost_center_id'] ?? null],
            ], $userId);

            $receipt->update(['journal_entry_id' => $entry->id]);
        });

        return back()->with('status', 'Opening cheque #'.$data['reference'].' (₱'.number_format($amount, 2).') recorded.');
    }

    public function storeClearingBatch(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
            'clearing_type' => ['required', 'in:card,gcash'],
            'batch_date' => ['required', 'date', 'before_or_equal:'.self::CUTOFF_DATE],
            'reference' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0.01'],
        ]);

        $amount = round((float) $data['amount'], 2);
        $userId = (int) $request->user()->id;

        DB::transaction(function () use ($data, $amount, $userId) {
            $code = $data['clearing_type'] === 'card' ? '1021' : '1020';
            $clearingAccount = $this->account($code);
            $obe = $this->account('3300');
            $journal = Journal::query()->where('code', 'GJ')->firstOrFail();
            $memo = 'Opening uncredited '.strtoupper($data['clearing_type'])." batch {$data['reference']} ({$data['batch_date']})";

            $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => self::CUTOFF_DATE,
                'reference' => $data['reference'],
                'memo' => $memo,
                'source_system' => 'opening_balance',
                'source_type' => 'opening_clearing',
            ], [
                ['account_id' => $clearingAccount->id, 'debit' => $amount, 'credit' => 0, 'memo' => $memo, 'cost_center_id' => $data['cost_center_id'] ?? null],
                ['account_id' => $obe->id, 'debit' => 0, 'credit' => $amount, 'memo' => 'Opening balance equity', 'cost_center_id' => $data['cost_center_id'] ?? null],
            ], $userId);
        });

        return back()->with('status', 'Opening clearing batch '.$data['reference'].' (₱'.number_format($amount, 2).') recorded.');
    }

    public function storeBankBalance(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        $amount = round((float) $data['amount'], 2);
        $userId = (int) $request->user()->id;
        $bank = $this->cash->bankAccountFor((int) $data['bank_account_id']);

        DB::transaction(function () use ($bank, $amount, $data, $userId) {
            $bankGl = ChartOfAccounts::ensureBankLedger($bank);
            $obe = $this->account('3300');
            $journal = Journal::query()->where('code', 'GJ')->firstOrFail();
            $memo = 'Opening reconciled bank balance as of '.self::CUTOFF_DATE." — {$bank->name}";

            $entry = $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => self::CUTOFF_DATE,
                'reference' => $data['reference'] ?: 'OB-BANK-'.$bank->code,
                'memo' => $memo,
                'source_system' => 'opening_balance',
                'source_type' => 'opening_bank',
                'source_id' => $bank->id,
            ], [
                ['account_id' => $bankGl->id, 'debit' => $amount, 'credit' => 0, 'memo' => $memo],
                ['account_id' => $obe->id, 'debit' => 0, 'credit' => $amount, 'memo' => 'Opening balance equity'],
            ], $userId);

            $line = $this->cash->recordBankLine($bank, [
                'txn_date' => self::CUTOFF_DATE,
                'description' => $memo,
                'amount' => $amount,
                'direction' => 'in',
                'reference' => $data['reference'] ?: 'OB-BANK-'.$bank->code,
                'source_type' => 'opening_bank',
                'source_id' => $bank->id,
                'journal_entry_id' => $entry->id,
            ]);
            $line->update(['is_cleared' => true, 'cleared_at' => now()]);
        });

        return back()->with('status', 'Opening bank balance for '.$bank->name.' (₱'.number_format($amount, 2).') recorded.');
    }

    /**
     * Section 7 & 8: Post the Opening Inventory balance as of Dec 31, 2026 directly from optical-new's live stock
     * valuation into JAM Opticus's books (Dr Inventory by category / Cr 3300 Opening Balance Equity).
     */
    public function storeInventoryBalance(Request $request, EntityContext $entityContext): RedirectResponse
    {
        $currentEntity = $entityContext->current();
        $productEntityCode = (string) config('optical.product_entity', 'JAM_OPTICUS');

        if (! $currentEntity || $currentEntity->code !== $productEntityCode) {
            throw ValidationException::withMessages([
                'inventory' => "Opening inventory from the optical-new API is posted under {$productEntityCode} only.",
            ]);
        }

        $alreadyPosted = JournalEntry::query()
            ->where('source_type', 'opening_inventory')
            ->where('status', '!=', 'void')
            ->first();

        if ($alreadyPosted) {
            throw ValidationException::withMessages([
                'inventory' => "Opening inventory has already been posted ({$alreadyPosted->entry_no}). Void it first if you need to re-post.",
            ]);
        }

        if (! $this->opticalStock->isConfigured()) {
            throw ValidationException::withMessages([
                'inventory' => 'The optical-new API connection is not configured.',
            ]);
        }

        $summary = $this->opticalStock->summary(fresh: true);
        $amount = round((float) ($summary['on_hand_value_total'] ?? 0), 2);
        $itemCount = (int) ($summary['on_hand_total'] ?? 0);

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'inventory' => 'The optical-new API returned a zero stock valuation; nothing was posted.',
            ]);
        }

        $userId = (int) $request->user()->id;

        DB::transaction(function () use ($amount, $itemCount, $userId, $summary) {
            $lines = [];
            foreach (($summary['on_hand_value_by_type'] ?? []) ?: ['' => $amount] as $type => $value) {
                if ($value <= 0) {
                    continue;
                }
                $code = $type ? (string) (1200 + WorkbookChart::category($type)) : '1209';
                $lines[] = ['account_id' => $this->account($code)->id, 'debit' => round($value, 2), 'credit' => 0, 'memo' => 'Opening inventory '.$type];
            }
            if (round(array_sum(array_column($lines, 'debit')), 2) !== $amount) {
                throw ValidationException::withMessages(['inventory' => 'Opening category values do not match the POS total.']);
            }
            $obe = $this->account('3300');
            $journal = Journal::query()->where('code', 'GJ')->firstOrFail();
            $memo = 'Opening inventory as of '.self::CUTOFF_DATE." from optical-new API ({$itemCount} items)";

            $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => self::CUTOFF_DATE,
                'reference' => 'OB-INV-'.self::CUTOFF_DATE,
                'memo' => $memo,
                'source_system' => 'opening_balance',
                'source_type' => 'opening_inventory',
            ], [
                ...$lines,
                ['account_id' => $obe->id, 'debit' => 0, 'credit' => $amount, 'memo' => 'Opening balance equity'],
            ], $userId);
        });

        return back()->with('status', 'Opening inventory of ₱'.number_format($amount, 2)." ({$itemCount} items) posted to inventory.");
    }

    public function storeAccountBalance(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
            'side' => ['required', 'in:debit,credit'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
            'memo' => ['nullable', 'string', 'max:255'],
        ]);

        $amount = round((float) $data['amount'], 2);
        $userId = (int) $request->user()->id;
        $account = Account::query()->findOrFail((int) $data['account_id']);

        if (in_array($account->code, self::DETAILED, true) || BankAccount::where('gl_account_id', $account->id)->exists() || DB::table('bank_account_entity')->where('gl_account_id', $account->id)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['account_id' => 'Use the dedicated opening balance form for this account.']);
        }
        DB::transaction(function () use ($account, $data, $amount, $userId) {
            $obe = $this->account('3300');
            $journal = Journal::query()->where('code', 'GJ')->firstOrFail();
            $isDebit = $data['side'] === 'debit';
            $memo = trim(($data['memo'] ?? '') ?: 'Opening balance as of '.self::CUTOFF_DATE." — {$account->code} {$account->name}");

            $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => self::CUTOFF_DATE,
                'reference' => 'OB-'.$account->code,
                'memo' => $memo,
                'source_system' => 'opening_balance',
                'source_type' => 'opening_account',
                'source_id' => $account->id,
            ], [
                [
                    'account_id' => $account->id,
                    'debit' => $isDebit ? $amount : 0,
                    'credit' => $isDebit ? 0 : $amount,
                    'memo' => $memo,
                    'cost_center_id' => $data['cost_center_id'] ?? null,
                ],
                [
                    'account_id' => $obe->id,
                    'debit' => $isDebit ? 0 : $amount,
                    'credit' => $isDebit ? $amount : 0,
                    'memo' => 'Opening balance equity',
                    'cost_center_id' => $data['cost_center_id'] ?? null,
                ],
            ], $userId);
        });

        return back()->with('status', 'Opening balance for '.$account->code.' '.$account->name.' recorded.');
    }

    protected function account(string $code): Account
    {
        return Account::query()->where('code', $code)->first()
            ?? throw ValidationException::withMessages(['account' => "Account {$code} is missing from this entity."]);
    }
}
