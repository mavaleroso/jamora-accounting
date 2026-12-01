<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriod;
use App\Models\AccountPeriodBalance;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Support\Facades\DB;

class TrialBalanceService
{
    public function getTrialBalance(int $periodId, ?int $costCenterId = null): array
    {
        $period = AccountingPeriod::findOrFail($periodId);

        if ($costCenterId === null) {
            $balances = AccountPeriodBalance::query()
                ->with(['account.accountType'])
                ->where('accounting_period_id', $periodId)
                ->get();

            if ($balances->isNotEmpty()) {
                return $this->formatBalances($balances);
            }
        }

        return $this->computeFromPostedLines($period, $costCenterId);
    }

    protected function formatBalances($balances): array
    {
        $result = [];

        foreach ($balances as $balance) {
            $debit = (float) $balance->closing_debit;
            $credit = (float) $balance->closing_credit;

            if ($debit == 0.0 && $credit == 0.0) {
                continue;
            }

            $result[] = [
                'account_id' => $balance->account_id,
                'account_code' => $balance->account->code,
                'account_name' => $balance->account->name,
                'classification' => $balance->account->accountType->classification,
                'debit' => $debit,
                'credit' => $credit,
            ];
        }

        usort($result, fn (array $a, array $b) => strcmp($a['account_code'], $b['account_code']));

        return $result;
    }

    protected function computeFromPostedLines(AccountingPeriod $period, ?int $costCenterId = null): array
    {
        $rows = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_entry_lines.account_id', '=', 'accounts.id')
            ->join('account_types', 'accounts.account_type_id', '=', 'account_types.id')
            ->where('journal_entries.accounting_period_id', $period->id)
            ->whereIn('journal_entries.status', JournalEntry::LEDGER_STATUSES)
            ->whereNull('journal_entries.deleted_at')
            ->when($costCenterId, fn ($q) => $q->where('journal_entry_lines.cost_center_id', $costCenterId))
            ->groupBy(
                'journal_entry_lines.account_id',
                'accounts.code',
                'accounts.name',
                'account_types.classification',
                'account_types.normal_balance'
            )
            ->select([
                'journal_entry_lines.account_id',
                'accounts.code as account_code',
                'accounts.name as account_name',
                'account_types.classification',
                'account_types.normal_balance',
                DB::raw('SUM(journal_entry_lines.debit) as total_debit'),
                DB::raw('SUM(journal_entry_lines.credit) as total_credit'),
            ])
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $net = round((float) $row->total_debit - (float) $row->total_credit, 2);

            if (abs($net) < 0.01) {
                continue;
            }

            $result[] = [
                'account_id' => $row->account_id,
                'account_code' => $row->account_code,
                'account_name' => $row->account_name,
                'classification' => $row->classification,
                'debit' => $net > 0 ? $net : 0.0,
                'credit' => $net < 0 ? abs($net) : 0.0,
            ];
        }

        usort($result, fn (array $a, array $b) => strcmp($a['account_code'], $b['account_code']));

        return $result;
    }
}
