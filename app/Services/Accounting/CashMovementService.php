<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\ChartOfAccounts;
use App\Support\EntityContext;
use App\Support\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Single place that decides which cash/bank GL account a receipt or disbursement hits, and that writes the
 * matching bank-register line. Every screen that moves money (collections, deposits, daily closings, bill payments,
 * direct cash/bank records, fund transfers, the optical sync) goes through here so the ledger, the bank register and
 * reconciliation always agree.
 */
class CashMovementService
{
    public const METHODS = ['cash', 'cheque', 'pdc', 'card', 'gcash', 'bank_transfer'];

    /** Legacy alias kept so existing check records continue to work alongside cheque. */
    public const LEGACY_METHODS = ['cash', 'cheque', 'check', 'pdc', 'card', 'gcash', 'e_wallet', 'bank_transfer'];

    /** Cash-side holding accounts a fund transfer or daily closing can move money out of (besides a bank account). */
    public const CLEARING_SOURCES = [
        'cash_on_hand' => '1002',
        'cheques_on_hand' => '1015',
        'pdc_on_hand' => '1022',
        'card_clearing' => '1021',
        'ewallet_clearing' => '1020',
    ];

    /** Bank and merchant fees deducted from card / e-wallet settlements. */
    public const BANK_FEES_ACCOUNT = '5381';

    /** Creditable withholding tax deducted by card acquirers or payers (BIR 2307). */
    public const CWT_ACCOUNT = '1320';

    public function __construct(protected JournalPostingService $journalPostingService) {}

    /**
     * A bank account the current company holds (or any active company bank account when $allowCrossEntity is true).
     */
    public function bankAccountFor(?int $bankAccountId, bool $allowCrossEntity = false): ?BankAccount
    {
        if (! $bankAccountId) {
            return null;
        }

        $bank = BankAccount::query()->withoutGlobalScope('entity')->findOrFail($bankAccountId);
        $entityId = app(EntityContext::class)->id();

        if (! $allowCrossEntity && $entityId && ! $bank->allowsEntity((int) $entityId)) {
            throw ValidationException::withMessages([
                'bank_account_id' => 'This bank account is not shared with this company.',
            ]);
        }

        if (! $bank->is_active) {
            throw ValidationException::withMessages(['bank_account_id' => 'This bank account is inactive.']);
        }

        return $bank;
    }

    /**
     * Cash-side GL account:
     * - For bank_transfer (or when a bank is explicitly given for a direct bank transaction), the bank's GL account;
     * - For cash, cheque, pdc, card, gcash: the respective holding / clearing account (PDF Section 5).
     */
    public function cashAccountFor(string $method, ?BankAccount $bank = null): Account
    {
        if ($bank && in_array($method, ['bank_transfer', 'bank'], true)) {
            return ChartOfAccounts::ensureBankLedger($bank, app(EntityContext::class)->id() ?? (int) $bank->entity_id);
        }

        if ($bank && $method === 'check') {
            return ChartOfAccounts::ensureBankLedger($bank, app(EntityContext::class)->id() ?? (int) $bank->entity_id);
        }

        $code = match ($method) {
            'cheque', 'check' => '1015',
            'pdc' => '1022',
            'card' => '1021',
            'gcash', 'e_wallet' => '1020',
            'bank_transfer', 'bank' => throw ValidationException::withMessages(['bank_account_id' => 'Select the bank account for this transfer.']),
            default => '1002',
        };

        return Account::query()->where('code', $code)->first()
            ?? Account::query()->where('code', '1002')->firstOrFail();
    }

    /**
     * Methods that go straight into a bank account on receipt (PDF Section 5: Bank transfer, plus legacy 'check').
     * Cheques ('cheque') and PDCs ('pdc') go to Cheques on hand / Post-dated cheques on hand first and move to the
     * bank via Daily Closing.
     */
    public function requiresBank(string $method): bool
    {
        return in_array($method, ['bank_transfer', 'check'], true);
    }

    /**
     * Create the journal entry for a source document. It waits for approval (System Settings), else it is posted
     * right away, unless source documents are set to stay drafts. A null user means the system recorded it.
     *
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $lines
     */
    public function journal(array $header, array $lines, ?int $userId = null): JournalEntry
    {
        $user = $userId ? User::query()->find($userId) : null;
        $entry = $this->journalPostingService->create($header, $lines, $user);

        if (app(SystemSettings::class)->approveSourceDocuments()) {
            $entry->update(['status' => 'pending']);
        } elseif (config('accounting.auto_post_source_documents', true)) {
            $entry = $this->journalPostingService->post($entry, $user);
        }

        return $entry;
    }

    /**
     * Record the bank-register line for a movement through a bank account, tagged with the company whose books it
     * is in (the current one, unless given).
     */
    public function recordBankLine(BankAccount $bank, array $data): BankTransaction
    {
        return BankTransaction::query()->create([
            'bank_account_id' => $bank->id,
            'entity_id' => $data['entity_id'] ?? app(EntityContext::class)->id() ?? $bank->entity_id,
            'txn_date' => $data['txn_date'],
            'description' => $data['description'],
            'amount' => round((float) $data['amount'], 2),
            'direction' => $data['direction'],
            'reference' => $data['reference'] ?? null,
            'source_type' => $data['source_type'] ?? 'direct_entry',
            'source_id' => $data['source_id'] ?? null,
            'journal_entry_id' => $data['journal_entry_id'] ?? null,
            'is_cleared' => false,
        ]);
    }

    /**
     * Move money between the entity's own cash/holding accounts: deposit cash or cheques on hand to the bank,
     * record a card or GCash settlement (net of merchant fee and tax withheld), move PDCs to cheques on hand,
     * move funds between two bank accounts, or withdraw cash.
     *
     *   Dr destination (amount − fee − tax_withheld)
     *   Dr Bank and Merchant Fees (fee)
     *   Dr Creditable Withholding Tax (tax_withheld)
     *   Cr source (amount)
     *
     * @param  array{txn_date: string, amount: float|string, fee?: float|string|null, tax_withheld?: float|string|null, from: string, to: string, reference?: string|null, description?: string|null, cost_center_id?: int|null}  $data
     */
    public function transfer(array $data, ?int $userId = null): JournalEntry
    {
        $amount = round((float) $data['amount'], 2);
        $fee = round((float) ($data['fee'] ?? 0), 2);
        $taxWithheld = round((float) ($data['tax_withheld'] ?? 0), 2);

        if ($data['from'] === $data['to']) {
            throw ValidationException::withMessages(['to' => 'Choose a different account to transfer to.']);
        }
        if ($fee < 0 || $taxWithheld < 0 || ($fee + $taxWithheld) >= $amount) {
            throw ValidationException::withMessages(['fee' => 'The fee and tax withheld must be less than the amount transferred.']);
        }

        [$fromAccount, $fromBank] = $this->transferEnd($data['from'], 'from');
        [$toAccount, $toBank] = $this->transferEnd($data['to'], 'to');
        $received = round($amount - $fee - $taxWithheld, 2);
        $memo = trim(($data['description'] ?? '') ?: "Transfer {$fromAccount->name} → {$toAccount->name}");
        $costCenterId = $data['cost_center_id'] ?? null;

        return DB::transaction(function () use ($data, $amount, $fee, $taxWithheld, $received, $fromAccount, $fromBank, $toAccount, $toBank, $memo, $costCenterId, $userId) {
            $lines = [['account_id' => $toAccount->id, 'debit' => $received, 'credit' => 0, 'memo' => $memo, 'cost_center_id' => $costCenterId]];
            if ($fee > 0) {
                $feeAccount = Account::query()->where('code', self::BANK_FEES_ACCOUNT)->first()
                    ?? throw ValidationException::withMessages(['fee' => 'Account '.self::BANK_FEES_ACCOUNT.' Bank and Merchant Fees is missing from this entity.']);
                $lines[] = ['account_id' => $feeAccount->id, 'debit' => $fee, 'credit' => 0, 'memo' => 'Bank / merchant fee', 'cost_center_id' => $costCenterId];
            }
            if ($taxWithheld > 0) {
                $cwtAccount = Account::query()->where('code', self::CWT_ACCOUNT)->first()
                    ?? throw ValidationException::withMessages(['tax_withheld' => 'Account '.self::CWT_ACCOUNT.' Creditable Withholding Tax is missing from this entity.']);
                $lines[] = ['account_id' => $cwtAccount->id, 'debit' => $taxWithheld, 'credit' => 0, 'memo' => 'Tax withheld on settlement', 'cost_center_id' => $costCenterId];
            }
            $lines[] = ['account_id' => $fromAccount->id, 'debit' => 0, 'credit' => $amount, 'memo' => $memo, 'cost_center_id' => $costCenterId];

            $entry = $this->journal([
                'journal_id' => Journal::query()->where('code', 'GJ')->firstOrFail()->id,
                'entry_date' => $data['txn_date'],
                'reference' => $data['reference'] ?? null,
                'memo' => $memo,
                'source_system' => 'cash_bank',
                'source_type' => 'fund_transfer',
            ], $lines, $userId);

            foreach ([[$fromBank, 'out', $amount], [$toBank, 'in', $received]] as [$bank, $direction, $value]) {
                if ($bank) {
                    $this->recordBankLine($bank, [
                        'txn_date' => $data['txn_date'],
                        'description' => $memo,
                        'amount' => $value,
                        'direction' => $direction,
                        'reference' => $data['reference'] ?? null,
                        'source_type' => 'fund_transfer',
                        'journal_entry_id' => $entry->id,
                    ]);
                }
            }

            return $entry;
        });
    }

    /**
     * @return array{0: Account, 1: BankAccount|null}
     */
    protected function transferEnd(string $key, string $field): array
    {
        if (str_starts_with($key, 'bank:')) {
            $bank = $this->bankAccountFor((int) substr($key, 5));

            return [$this->cashAccountFor('bank_transfer', $bank), $bank];
        }

        $code = self::CLEARING_SOURCES[$key] ?? throw ValidationException::withMessages([$field => 'Choose a cash or bank account.']);

        return [
            Account::query()->where('code', $code)->first()
                ?? throw ValidationException::withMessages([$field => "Account {$code} is missing from this entity."]),
            null,
        ];
    }

    /**
     * Cash/bank GL account ids. Manual (non-cash) journals may not touch these; cash moves through the
     * dedicated receipt/payment/daily-closing/transfer screens instead.
     *
     * @return list<int>
     */
    public function cashAccountIds(): array
    {
        $codes = array_values(array_filter([
            '1001', '1011', '1012', '1013', '1014',
            config('accounting.default_accounts.cash_on_hand', '1002'),
            config('accounting.default_accounts.cash_in_bank', '1010'),
            config('accounting.default_accounts.cheques_on_hand', '1015'),
            config('accounting.default_accounts.pdc_on_hand', '1022'),
            config('accounting.default_accounts.card_clearing', '1021'),
            config('accounting.default_accounts.ewallet_clearing', '1020'),
        ]));

        $bankGlIds = BankAccount::query()->withoutGlobalScope('entity')->whereNotNull('gl_account_id')->pluck('gl_account_id');
        if (Schema::hasTable('bank_account_entity')) {
            $bankGlIds = $bankGlIds->merge(DB::table('bank_account_entity')->whereNotNull('gl_account_id')->pluck('gl_account_id'));
        }

        return Account::query()->whereIn('code', $codes)->pluck('id')
            ->merge($bankGlIds)
            ->unique()->map(fn ($id) => (int) $id)->values()->all();
    }
}
