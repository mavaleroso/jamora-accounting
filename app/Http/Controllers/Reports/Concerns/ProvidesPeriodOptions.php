<?php

namespace App\Http\Controllers\Reports\Concerns;

use App\Models\AccountingPeriod;
use App\Models\CostCenter;

trait ProvidesPeriodOptions
{
    /**
     * @return list<array<string, mixed>>
     */
    protected function branchOptions(): array
    {
        return CostCenter::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (CostCenter $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
            ])
            ->values()
            ->all();
    }
    /**
     * @return list<array<string, mixed>>
     */
    protected function periodOptions(): array
    {
        return AccountingPeriod::query()
            ->with('fiscalYear:id,code')
            ->whereIn('status', ['open', 'soft-closed', 'closed'])
            ->orderByDesc('start_date')
            ->get()
            ->map(fn (AccountingPeriod $period) => [
                'id' => $period->id,
                'period_no' => $period->period_no,
                'start_date' => $period->start_date->toDateString(),
                'end_date' => $period->end_date->toDateString(),
                'status' => $period->status,
                'fiscal_year' => $period->fiscalYear ? [
                    'id' => $period->fiscalYear->id,
                    'code' => $period->fiscalYear->code,
                ] : null,
            ])
            ->values()
            ->all();
    }
}
