<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\CollectionReceipt;
use App\Models\DailyClosing;
use App\Models\DailyClosingDeposit;
use App\Models\Entity;
use App\Models\Journal;
use App\Support\ChartOfAccounts;
use App\Support\EntityContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Section 5.1 of the JAM Accounting System specification:
 *  - Daily closing replaces the handwritten Cashier's Report.
 *  - One numbered closing per branch per day.
 *  - Collections by mode are totalled by the system from that day's receipts (not typed).
 *  - Cash counted is typed by the cashier; Short / over = cash counted − cash collected, posted to Cash shortage (5490) or overage (4440).
 *  - Deposit lines post Dr Bank, Cr Cash on hand (1000) or Cheques on hand (1015).
 *  - When one company's collection is deposited into another company's bank account (Section 9), the system records
 *    Due from Related Entities (1400) in the collecting company and Due to Related Entities (2600) in the bank owner.
 */
class DailyClosingService
{
    public function __construct(
        protected CashMovementService $cash,
        protected EntityContext $entityContext,
    ) {}

    /**
     * Compute the system-totalled collections by mode for a branch and date, plus undeposited cheques on hand.
     *
     * @return array{
     *     cash_collected: float,
     *     cheque_collected: float,
     *     pdc_collected: float,
     *     card_collected: float,
     *     gcash_collected: float,
     *     bank_transfer_collected: float,
     *     total_collected: float,
     *     receipt_count: int,
     *     undeposited_cheques: list<array<string, mixed>>
     * }
     */
    public function summarizeDay(?int $costCenterId, string $date): array
    {
        $receipts = CollectionReceipt::query()
            ->where('status', 'posted')
            ->where('is_opening_balance', false)
            ->whereDate('receipt_date', $date)
            ->when($costCenterId, fn ($q) => $q->where('cost_center_id', $costCenterId))
            ->get();

        $byMode = [
            'cash' => 0.0,
            'cheque' => 0.0,
            'pdc' => 0.0,
            'card' => 0.0,
            'gcash' => 0.0,
            'bank_transfer' => 0.0,
        ];

        foreach ($receipts as $r) {
            $mode = match ($r->payment_method) {
                'check' => 'cheque',
                'e_wallet' => 'gcash',
                default => $r->payment_method,
            };
            if (array_key_exists($mode, $byMode)) {
                $byMode[$mode] = round($byMode[$mode] + (float) $r->amount_received, 2);
            }
        }

        // Cheques ready for deposit (dated cheques on hand + matured PDCs)
        $cheques = CollectionReceipt::query()
            ->with('partner:id,code,name')
            ->where('status', 'posted')
            ->where(function ($q) {
                $q->where(fn ($sub) => $sub->whereIn('payment_method', ['cheque', 'check'])->where('cheque_status', 'on_hand'))
                    ->orWhere(fn ($sub) => $sub->where('payment_method', 'pdc')->where('cheque_status', 'matured'));
            })
            ->when($costCenterId, fn ($q) => $q->where('cost_center_id', $costCenterId))
            ->orderBy('cheque_date')
            ->orderBy('id')
            ->get()
            ->map(fn (CollectionReceipt $c) => [
                'id' => $c->id,
                'receipt_no' => $c->receipt_no,
                'receipt_date' => $c->receipt_date?->toDateString(),
                'partner_name' => $c->partner?->name ?? '—',
                'reference' => $c->reference,
                'cheque_bank' => $c->cheque_bank,
                'cheque_date' => $c->cheque_date?->toDateString(),
                'amount' => round((float) $c->amount_received, 2),
            ])
            ->values()
            ->all();

        return [
            'cash_collected' => $byMode['cash'],
            'cheque_collected' => $byMode['cheque'],
            'pdc_collected' => $byMode['pdc'],
            'card_collected' => $byMode['card'],
            'gcash_collected' => $byMode['gcash'],
            'bank_transfer_collected' => $byMode['bank_transfer'],
            'total_collected' => round(array_sum($byMode), 2),
            'receipt_count' => $receipts->count(),
            'undeposited_cheques' => $cheques,
        ];
    }

    /**
     * Record and post a branch's Daily Closing for a date.
     *
     * @param  array{
     *     cost_center_id: int,
     *     closing_date: string,
     *     report_no?: string|null,
     *     cash_counted: float|string,
     *     notes?: string|null,
     *     cheque_receipt_ids?: list<int>,
     *     deposits?: list<array{deposit_slip_no: string, source_mode: 'cash'|'cheque', bank_account_id: int, amount: float|string}>
     * }  $data
     */
    public function create(array $data, int $userId): DailyClosing
    {
        $entity = $this->entityContext->current() ?? throw ValidationException::withMessages(['entity' => 'Select a company first.']);
        $costCenterId = (int) $data['cost_center_id'];
        $date = $data['closing_date'];

        $exists = DailyClosing::query()
            ->where('cost_center_id', $costCenterId)
            ->whereDate('closing_date', $date)
            ->where('status', '!=', 'void')
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'closing_date' => 'A daily closing has already been recorded for this branch and date.',
            ]);
        }

        $summary = $this->summarizeDay($costCenterId, $date);
        $cashCounted = round((float) $data['cash_counted'], 2);
        $shortOver = round($cashCounted - $summary['cash_collected'], 2);
        $reportNo = filled($data['report_no'] ?? null) ? trim((string) $data['report_no']) : $this->nextReportNo();

        $deposits = array_values(array_filter(
            $data['deposits'] ?? [],
            fn (array $d) => round((float) ($d['amount'] ?? 0), 2) > 0
        ));

        foreach ($deposits as $i => $dep) {
            if (empty(trim((string) ($dep['deposit_slip_no'] ?? '')))) {
                throw ValidationException::withMessages(["deposits.{$i}.deposit_slip_no" => 'Deposit slip number is required.']);
            }
            if (empty($dep['bank_account_id'])) {
                throw ValidationException::withMessages(["deposits.{$i}.bank_account_id" => 'Select the bank account.']);
            }
        }

        return DB::transaction(function () use ($entity, $costCenterId, $date, $reportNo, $summary, $cashCounted, $shortOver, $deposits, $data, $userId) {
            $closing = DailyClosing::query()->create([
                'entity_id' => $entity->id,
                'cost_center_id' => $costCenterId,
                'closing_date' => $date,
                'report_no' => $reportNo,
                'cash_collected' => $summary['cash_collected'],
                'cheque_collected' => $summary['cheque_collected'],
                'pdc_collected' => $summary['pdc_collected'],
                'card_collected' => $summary['card_collected'],
                'gcash_collected' => $summary['gcash_collected'],
                'bank_transfer_collected' => $summary['bank_transfer_collected'],
                'cash_counted' => $cashCounted,
                'short_over' => $shortOver,
                'status' => 'posted',
                'prepared_by' => $userId,
                'prepared_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            // Link that day's receipts to this closing.
            CollectionReceipt::query()
                ->where('status', 'posted')
                ->where('is_opening_balance', false)
                ->whereDate('receipt_date', $date)
                ->where('cost_center_id', $costCenterId)
                ->update(['daily_closing_id' => $closing->id]);

            // 1. Post Cash Short / Over if cash_counted != cash_collected
            if (abs($shortOver) >= 0.01) {
                $cashOnHand = $this->account('1002', $entity->id);
                $shortOverAccount = $this->account($shortOver > 0 ? '4440' : '5490', $entity->id);
                $journal = Journal::query()->where('code', 'GJ')->firstOrFail();
                $absDiff = round(abs($shortOver), 2);
                $isOverage = $shortOver > 0;
                $memo = ($isOverage ? 'Cash overage' : 'Cash shortage')." — Daily closing {$reportNo}";

                $shortOverEntry = $this->cash->journal([
                    'journal_id' => $journal->id,
                    'entry_date' => $date,
                    'reference' => $reportNo,
                    'memo' => $memo,
                    'source_system' => 'accounting',
                    'source_type' => 'daily_closing',
                    'source_id' => $closing->id,
                ], [
                    [
                        'account_id' => $isOverage ? $cashOnHand->id : $shortOverAccount->id,
                        'debit' => $absDiff,
                        'credit' => 0,
                        'memo' => $memo,
                        'cost_center_id' => $costCenterId,
                    ],
                    [
                        'account_id' => $isOverage ? $shortOverAccount->id : $cashOnHand->id,
                        'debit' => 0,
                        'credit' => $absDiff,
                        'memo' => $memo,
                        'cost_center_id' => $costCenterId,
                    ],
                ], $userId);

                $closing->update(['journal_entry_id' => $shortOverEntry->id]);
            }

            // 2. Post each Deposit Slip line (Cash on hand or Cheques on hand -> Bank)
            foreach ($deposits as $dep) {
                $this->postDepositLine($closing, $entity, $dep, $userId);
            }

            // Mark selected cheques as deposited if cheque deposit lines were posted
            if (! empty($data['cheque_receipt_ids'])) {
                CollectionReceipt::query()
                    ->whereIn('id', array_map('intval', (array) $data['cheque_receipt_ids']))
                    ->where(function ($q) {
                        $q->where(fn ($sub) => $sub->whereIn('payment_method', ['cheque', 'check'])->where('cheque_status', 'on_hand'))
                            ->orWhere(fn ($sub) => $sub->where('payment_method', 'pdc')->where('cheque_status', 'matured'));
                    })
                    ->update(['cheque_status' => 'deposited', 'daily_closing_id' => $closing->id]);
            } elseif (collect($deposits)->contains(fn (array $d) => ($d['source_mode'] ?? 'cash') === 'cheque')) {
                CollectionReceipt::query()
                    ->where('cost_center_id', $costCenterId)
                    ->whereDate('receipt_date', '<=', $date)
                    ->where(function ($q) {
                        $q->where(fn ($sub) => $sub->whereIn('payment_method', ['cheque', 'check'])->where('cheque_status', 'on_hand'))
                            ->orWhere(fn ($sub) => $sub->where('payment_method', 'pdc')->where('cheque_status', 'matured'));
                    })
                    ->update(['cheque_status' => 'deposited', 'daily_closing_id' => $closing->id]);
            }

            return $closing->fresh(['costCenter', 'deposits.bankAccount', 'preparedByUser', 'approvedByUser', 'journalEntry']);
        });
    }

    public function approve(DailyClosing $closing, int $userId): DailyClosing
    {
        $closing->update([
            'status' => 'approved',
            'approved_by' => $userId,
            'approved_at' => now(),
        ]);

        return $closing->fresh(['costCenter', 'deposits.bankAccount', 'preparedByUser', 'approvedByUser']);
    }

    /**
     * Post a single deposit slip from Daily Closing:
     * - Same company bank: Dr Bank (1011+), Cr Cash on hand (1000) / Cheques on hand (1015).
     * - Another company's bank (Section 9):
     *     Collecting company: Dr Due from Related Entities (1400), Cr Cash on hand (1000) / Cheques on hand (1015)
     *     Bank owner company: Dr Bank (1011+), Cr Due to Related Entities (2600)
     */
    protected function postDepositLine(DailyClosing $closing, Entity $collector, array $dep, int $userId): DailyClosingDeposit
    {
        $bank = $this->cash->bankAccountFor((int) $dep['bank_account_id'], allowCrossEntity: true);
        $sourceMode = ($dep['source_mode'] ?? 'cash') === 'cheque' ? 'cheque' : 'cash';
        $sourceCode = $sourceMode === 'cheque' ? '1015' : '1002';
        $sourceAccount = $this->account($sourceCode, $collector->id);
        $amount = round((float) $dep['amount'], 2);
        $slipNo = trim((string) $dep['deposit_slip_no']);
        $date = $closing->closing_date->toDateString();
        $costCenterId = $closing->cost_center_id;

        $sameCompany = (int) $bank->entity_id === (int) $collector->id;
        $journal = Journal::query()->where('code', 'GJ')->firstOrFail();

        if ($sameCompany) {
            $bankGl = ChartOfAccounts::ensureBankLedger($bank, $collector->id);
            $memo = "Daily closing {$closing->report_no} — Deposit slip {$slipNo} ({$sourceMode})";

            $entry = $this->cash->journal([
                'journal_id' => $journal->id,
                'entry_date' => $date,
                'reference' => $slipNo,
                'memo' => $memo,
                'source_system' => 'accounting',
                'source_type' => 'daily_closing_deposit',
                'source_id' => $closing->id,
            ], [
                ['account_id' => $bankGl->id, 'debit' => $amount, 'credit' => 0, 'memo' => $memo, 'cost_center_id' => $costCenterId],
                ['account_id' => $sourceAccount->id, 'debit' => 0, 'credit' => $amount, 'memo' => $memo, 'cost_center_id' => $costCenterId],
            ], $userId);

            $this->cash->recordBankLine($bank, [
                'entity_id' => $collector->id,
                'txn_date' => $date,
                'description' => $memo,
                'amount' => $amount,
                'direction' => 'in',
                'reference' => $slipNo,
                'source_type' => 'daily_closing_deposit',
                'source_id' => $closing->id,
                'journal_entry_id' => $entry->id,
            ]);

            return DailyClosingDeposit::query()->create([
                'daily_closing_id' => $closing->id,
                'deposit_slip_no' => $slipNo,
                'source_mode' => $sourceMode,
                'bank_account_id' => $bank->id,
                'amount' => $amount,
                'journal_entry_id' => $entry->id,
            ]);
        }

        // Cross-company bank deposit (PDF Section 9): record Due from / Due to between the two companies.
        $bankOwner = Entity::query()->findOrFail($bank->entity_id);
        $dueFrom = $this->account('1120', $collector->id);
        $collectorMemo = "Daily closing {$closing->report_no} — Deposit slip {$slipNo} into {$bankOwner->name} bank ({$bank->name})";

        $collectorEntry = $this->cash->journal([
            'journal_id' => $journal->id,
            'entry_date' => $date,
            'reference' => $slipNo,
            'memo' => $collectorMemo,
            'source_system' => 'accounting',
            'source_type' => 'daily_closing_deposit',
            'source_id' => $closing->id,
        ], [
            ['account_id' => $dueFrom->id, 'debit' => $amount, 'credit' => 0, 'memo' => "Due from {$bankOwner->name}", 'cost_center_id' => $costCenterId],
            ['account_id' => $sourceAccount->id, 'debit' => 0, 'credit' => $amount, 'memo' => $collectorMemo, 'cost_center_id' => $costCenterId],
        ], $userId);

        $ownerEntry = $this->entityContext->runAs($bankOwner, function () use ($bank, $bankOwner, $collector, $closing, $slipNo, $amount, $date, $userId) {
            $bankGl = ChartOfAccounts::ensureBankLedger($bank, $bankOwner->id);
            $dueTo = $this->account('2230', $bankOwner->id);
            $ownerJournal = Journal::query()->where('code', 'GJ')->firstOrFail();
            $ownerMemo = "Deposit slip {$slipNo} from {$collector->name} daily closing {$closing->report_no}";

            $entry = $this->cash->journal([
                'journal_id' => $ownerJournal->id,
                'entry_date' => $date,
                'reference' => $slipNo,
                'memo' => $ownerMemo,
                'source_system' => 'accounting',
                'source_type' => 'daily_closing_intercompany',
                'source_id' => $closing->id,
            ], [
                ['account_id' => $bankGl->id, 'debit' => $amount, 'credit' => 0, 'memo' => $ownerMemo],
                ['account_id' => $dueTo->id, 'debit' => 0, 'credit' => $amount, 'memo' => "Due to {$collector->name}"],
            ], $userId);

            $this->cash->recordBankLine($bank, [
                'entity_id' => $bankOwner->id,
                'txn_date' => $date,
                'description' => $ownerMemo,
                'amount' => $amount,
                'direction' => 'in',
                'reference' => $slipNo,
                'source_type' => 'daily_closing_deposit',
                'source_id' => $closing->id,
                'journal_entry_id' => $entry->id,
            ]);

            return $entry;
        });

        return DailyClosingDeposit::query()->create([
            'daily_closing_id' => $closing->id,
            'deposit_slip_no' => $slipNo,
            'source_mode' => $sourceMode,
            'bank_account_id' => $bank->id,
            'amount' => $amount,
            'journal_entry_id' => $collectorEntry->id,
            'intercompany_journal_entry_id' => $ownerEntry->id,
        ]);
    }

    public function nextReportNo(): string
    {
        $prefix = 'DC-'.Carbon::now('Asia/Manila')->format('Ym').'-';
        $last = DailyClosing::query()
            ->where('report_no', 'like', $prefix.'%')
            ->orderByDesc('report_no')
            ->value('report_no');
        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    protected function account(string $code, int $entityId): Account
    {
        $account = Account::withoutGlobalScope('entity')
            ->where('entity_id', $entityId)
            ->where('code', $code)
            ->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'account' => "Account {$code} is missing from entity {$entityId}'s chart of accounts.",
            ]);
        }

        return $account;
    }
}
