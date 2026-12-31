<?php

namespace App\Services\Reports;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Bill;
use App\Models\CollectionReceipt;
use App\Models\CustomerDeposit;
use App\Models\DailyClosing;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\InvoiceReceivable;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\Optical\ClinicValuation;
use App\Support\EntityContext;
use App\Support\WithholdingTax;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Operating & tax reports (Section 9 of the JAM Accounting System specification), per company and per branch:
 *  - daily-sales: Daily Sales Summary
 *  - sales-register: Sales Register (with VATable sales, VAT-exempt sales, discounts and output VAT)
 *  - senior-pwd: Senior / PWD Discount List (with name and ID no.)
 *  - vat-summary: VAT Summary
 *  - cogs: Cost of Goods Sold
 *  - collections: Collection Report by Mode
 *  - daily-closings: Daily Closing Report
 *  - cwt-2307: List of Tax Withheld (BIR 2307) by Payer
 *  - ewt-2307: Expanded Withholding Tax on Supplier Bills (BIR 2307)
 *  - cheques-on-hand: List of Cheques & PDCs on Hand
 *  - customer-statement: Customer / Payer Statement of Account
 *  - deposits: Customer Deposits Liability
 */
class OperationalReportService
{
    public const REPORTS = [
        'daily-sales' => ['title' => 'Daily Sales Summary', 'mode' => 'range', 'permission' => 'reports.daily-sales.view'],
        'sales-register' => ['title' => 'Sales Register', 'mode' => 'range', 'permission' => 'reports.daily-sales.view'],
        'senior-pwd' => ['title' => 'Senior / PWD Discount List', 'mode' => 'range', 'permission' => 'reports.daily-sales.view'],
        'vat-summary' => ['title' => 'VAT Summary', 'mode' => 'range', 'permission' => 'reports.vat-summary.view'],
        'cogs' => ['title' => 'Cost of Goods Sold', 'mode' => 'range', 'permission' => 'reports.income-statement.view'],
        'collections' => ['title' => 'Collections by Payment Method', 'mode' => 'range', 'permission' => 'reports.daily-sales.view'],
        'daily-closings' => ['title' => 'Daily Closing Report', 'mode' => 'range', 'permission' => 'reports.daily-sales.view'],
        'cwt-2307' => ['title' => 'Tax Withheld by Payer (BIR 2307)', 'mode' => 'range', 'permission' => 'reports.vat-summary.view'],
        'ewt-2307' => ['title' => 'Supplier Withholding Tax (BIR 2307)', 'mode' => 'range', 'permission' => 'reports.vat-summary.view'],
        'cheques-on-hand' => ['title' => 'Cheques & PDCs on Hand', 'mode' => 'as_of', 'permission' => 'reports.daily-sales.view'],
        'bank-ledger' => ['title' => 'Bank Ledger', 'mode' => 'range', 'permission' => 'banks.view'],
        'customer-statement' => ['title' => 'Customer / Payer Statements', 'mode' => 'range', 'permission' => 'reports.ar-aging.view'],
        'deposits' => ['title' => 'Customer Deposits Liability', 'mode' => 'as_of', 'permission' => 'reports.ar-aging.view'],
    ];

    /** Invoice statuses that count as sales. */
    protected const SOLD = ['confirmed', 'partially_paid', 'paid'];

    protected const METHOD_LABELS = [
        'cash' => 'Cash',
        'cheque' => 'Cheque',
        'check' => 'Cheque',
        'pdc' => 'Post-dated cheque',
        'card' => 'Card',
        'gcash' => 'GCash',
        'e_wallet' => 'GCash',
        'bank_transfer' => 'Bank transfer',
    ];

    /**
     * @param  array{date_from?: string|null, date_to?: string|null, as_of?: string|null, cost_center_id?: int|null, partner_id?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function build(string $report, array $filters): array
    {
        $definition = self::REPORTS[$report] ?? throw new InvalidArgumentException("Unknown report {$report}.");
        $today = Carbon::now('Asia/Manila');
        $from = ($filters['date_from'] ?? null) ?: $today->copy()->startOfMonth()->toDateString();
        $to = ($filters['date_to'] ?? null) ?: $today->toDateString();
        $asOf = ($filters['as_of'] ?? null) ?: $today->toDateString();
        $branchId = isset($filters['cost_center_id']) && $filters['cost_center_id'] ? (int) $filters['cost_center_id'] : null;
        $partnerId = isset($filters['partner_id']) && $filters['partner_id'] ? (int) $filters['partner_id'] : null;
        $bankAccountId = isset($filters['bank_account_id']) && $filters['bank_account_id'] ? (int) $filters['bank_account_id'] : null;

        $body = match ($report) {
            'daily-sales' => $this->dailySales($from, $to, $branchId),
            'sales-register' => $this->salesRegister($from, $to, $branchId),
            'senior-pwd' => $this->seniorPwdDiscounts($from, $to, $branchId),
            'vat-summary' => $this->vatSummary($from, $to, $branchId),
            'cogs' => $this->cogs($from, $to, $branchId),
            'collections' => $this->collections($from, $to, $branchId),
            'daily-closings' => $this->dailyClosings($from, $to, $branchId),
            'cwt-2307' => $this->cwtByPayer($from, $to, $branchId),
            'ewt-2307' => $this->withholding($from, $to),
            'cheques-on-hand' => $this->chequesOnHand($asOf, $branchId),
            'bank-ledger' => $this->bankLedger($from, $to, $bankAccountId),
            'customer-statement' => $this->customerStatement($from, $to, $branchId, $partnerId),
            'deposits' => $this->deposits($asOf),
        };

        $filterOut = $definition['mode'] === 'as_of'
            ? ['as_of' => $asOf, 'cost_center_id' => $branchId, 'partner_id' => $partnerId, 'bank_account_id' => $bankAccountId]
            : ['date_from' => $from, 'date_to' => $to, 'cost_center_id' => $branchId, 'partner_id' => $partnerId, 'bank_account_id' => $bankAccountId];

        return [
            'key' => $report,
            'title' => $definition['title'],
            'mode' => $definition['mode'],
            'filters' => $filterOut,
            'entity' => app(EntityContext::class)->current()?->name,
            'notes' => [],
            'totals' => null,
            ...$body,
        ];
    }

    /**
     * Sales recorded per day: invoices issued, split between products and services.
     */
    protected function dailySales(string $from, string $to, ?int $branchId = null): array
    {
        $invoices = Invoice::query()
            ->whereIn('status', self::SOLD)
            ->where('is_opening_balance', false)
            ->when($branchId, fn ($q) => $q->where('cost_center_id', $branchId))
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to);

        $byDay = (clone $invoices)
            ->select([
                'invoice_date',
                DB::raw('COUNT(*) as invoices'),
                DB::raw('SUM(total_amount + discount_amount) as gross'),
                DB::raw('SUM(discount_amount) as discounts'),
                DB::raw('SUM(total_amount) as net'),
                DB::raw('SUM(vat_amount) as vat'),
            ])
            ->groupBy('invoice_date')
            ->orderBy('invoice_date')
            ->get()
            ->keyBy(fn ($r) => substr((string) $r->invoice_date, 0, 10));

        $products = InvoiceLine::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.entity_id', app(EntityContext::class)->id())
            ->whereNull('invoices.deleted_at')
            ->where('invoices.is_opening_balance', false)
            ->whereIn('invoices.status', self::SOLD)
            ->when($branchId, fn ($q) => $q->where('invoices.cost_center_id', $branchId))
            ->whereDate('invoices.invoice_date', '>=', $from)->whereDate('invoices.invoice_date', '<=', $to)
            ->select(['invoices.invoice_date', DB::raw("SUM(CASE WHEN invoice_lines.line_type = 'product' THEN invoice_lines.amount ELSE 0 END) as products")])
            ->groupBy('invoices.invoice_date')
            ->get()
            ->keyBy(fn ($r) => substr((string) $r->invoice_date, 0, 10));

        if (! $branchId && app(EntityContext::class)->current()?->code === 'JAM_OPTICUS') {
            foreach ($this->wholesaleTransfers($from, $to) as $transfer) {
                $date = $transfer['date'];
                $day = $byDay->get($date) ?? (object) ['invoices' => 0, 'gross' => 0, 'discounts' => 0, 'net' => 0, 'vat' => 0];
                $day->invoices++;
                $day->gross += $transfer['total_due'];
                $day->net += $transfer['total_due'];
                $day->vat += $transfer['output_vat'];
                $byDay->put($date, $day);
                $products->put($date, (object) ['products' => ($products[$date]->products ?? 0) + $transfer['total_due']]);
            }
        }
        $rows = $byDay->sortKeys()->map(function ($r, string $day) use ($products) {
            $net = round((float) $r->net, 2);
            $productNet = round((float) ($products[$day]->products ?? 0), 2);

            return [
                'date' => $day,
                'invoices' => (int) $r->invoices,
                'gross' => round((float) $r->gross, 2),
                'discounts' => round((float) $r->discounts, 2),
                'net' => $net,
                'vat' => round((float) $r->vat, 2),
                'net_of_vat' => round($net - (float) $r->vat, 2),
                'products' => $productNet,
                'services' => round($net - $productNet, 2),
            ];
        })->values()->all();

        $totals = $this->sum($rows, ['invoices', 'gross', 'discounts', 'net', 'vat', 'net_of_vat', 'products', 'services']);

        return [
            'summary' => [
                ['label' => 'Net sales (VAT-inclusive)', 'value' => $totals['net'], 'format' => 'currency'],
                ['label' => 'Output VAT', 'value' => $totals['vat'], 'format' => 'currency'],
                ['label' => 'Discounts given', 'value' => $totals['discounts'], 'format' => 'currency'],
                ['label' => 'Invoices', 'value' => $totals['invoices'], 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'invoices', 'label' => 'Invoices', 'format' => 'number', 'align' => 'right'],
                ['key' => 'gross', 'label' => 'Gross', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'discounts', 'label' => 'Discounts', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'net', 'label' => 'Net sales', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'vat', 'label' => 'VAT', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'net_of_vat', 'label' => 'Net of VAT', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'products', 'label' => 'Products', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'services', 'label' => 'Services', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['date' => 'Total', ...$totals],
        ];
    }

    /**
     * Section 9: Sales register with VATable sales, VAT-exempt sales, discounts and output VAT.
     */
    private function wholesaleTransfers(string $from, string $to): array
    {
        $rows = [];
        foreach (DB::table('clinic_inbox')->whereNotNull('wholesale_reference')->where('status', 'posted')->cursor() as $record) {
            $event = json_decode($record->payload, true, flags: JSON_THROW_ON_ERROR);
            $date = substr($event['occurred_at'], 0, 10);
            if ($date < $from || $date > $to) {
                continue;
            }
            $net = 0;
            foreach ($event['lines'] as $line) {
                $net += ClinicValuation::net($line['unit_cents']) * $line['quantity'];
            }
            $rows[] = [
                'date' => $date, 'branch' => 'JAM Opticus', 'invoice_no' => $record->wholesale_reference,
                'job_slip_no' => $event['slip'], 'patient' => 'A. Jamora Optical', 'payers' => '',
                'vatable_sales' => $net / 100, 'vat_exempt_sales' => 0, 'discounts' => 0,
                'output_vat' => ($event['delta_cents'] - $net) / 100, 'total_due' => $event['delta_cents'] / 100,
                'input_eligible' => (bool) $record->input_vat,
            ];
        }

        return $rows;
    }

    protected function salesRegister(string $from, string $to, ?int $branchId = null): array
    {
        $invoices = Invoice::query()
            ->with(['partner:id,code,name', 'costCenter:id,code,name', 'receivables.partner:id,code,name'])
            ->whereIn('status', self::SOLD)
            ->where('is_opening_balance', false)
            ->when($branchId, fn ($q) => $q->where('cost_center_id', $branchId))
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)
            ->orderBy('invoice_date')
            ->orderBy('invoice_no')
            ->get();

        $rows = $invoices->map(function (Invoice $i) {
            $payers = $i->receivables
                ->where('role', 'payer')
                ->map(fn ($r) => $r->partner?->name)
                ->filter()
                ->implode(', ');

            $vatableSales = (float) $i->vatable_sales > 0
                ? round((float) $i->vatable_sales, 2)
                : ((float) $i->vat_amount > 0 ? round((float) $i->total_amount - (float) $i->vat_amount, 2) : 0.0);

            $vatExemptSales = (float) $i->vat_exempt_sales > 0
                ? round((float) $i->vat_exempt_sales, 2)
                : ($i->is_vat_exempt ? round((float) $i->subtotal, 2) : 0.0);

            return [
                'date' => $i->invoice_date?->toDateString(),
                'branch' => $i->costCenter?->name ?? '—',
                'invoice_no' => $i->bir_si_or_no ?: $i->invoice_no,
                'job_slip_no' => $i->job_slip_no ?: '—',
                'patient' => $i->partner?->name ?? '—',
                'payers' => $payers !== '' ? $payers : '—',
                'vatable_sales' => $vatableSales,
                'vat_exempt_sales' => $vatExemptSales,
                'discounts' => round((float) $i->discount_amount, 2),
                'output_vat' => round((float) $i->vat_amount, 2),
                'total_due' => round((float) $i->total_amount, 2),
            ];
        })->values()->all();

        if (! $branchId && app(EntityContext::class)->current()?->code === 'JAM_OPTICUS') {
            $rows = array_merge($rows, $this->wholesaleTransfers($from, $to));
            usort($rows, fn ($a, $b) => $a['date'] <=> $b['date']);
        }

        $totals = $this->sum($rows, ['vatable_sales', 'vat_exempt_sales', 'discounts', 'output_vat', 'total_due']);

        return [
            'summary' => [
                ['label' => 'VATable sales', 'value' => $totals['vatable_sales'], 'format' => 'currency'],
                ['label' => 'VAT-exempt sales', 'value' => $totals['vat_exempt_sales'], 'format' => 'currency'],
                ['label' => 'Discounts', 'value' => $totals['discounts'], 'format' => 'currency'],
                ['label' => 'Output VAT', 'value' => $totals['output_vat'], 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'branch', 'label' => 'Branch', 'format' => 'text'],
                ['key' => 'invoice_no', 'label' => 'Sales invoice no.', 'format' => 'text'],
                ['key' => 'job_slip_no', 'label' => 'Job slip no.', 'format' => 'text'],
                ['key' => 'patient', 'label' => 'Patient / Customer', 'format' => 'text'],
                ['key' => 'payers', 'label' => 'Payer(s)', 'format' => 'text'],
                ['key' => 'vatable_sales', 'label' => 'VATable sales', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'vat_exempt_sales', 'label' => 'VAT-exempt sales', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'discounts', 'label' => 'Discounts', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'output_vat', 'label' => 'Output VAT', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'total_due', 'label' => 'Total due', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['date' => 'Total', 'branch' => '', 'invoice_no' => '', 'job_slip_no' => '', 'patient' => '', 'payers' => '', ...$totals],
        ];
    }

    /**
     * Section 9: Senior / PWD discount list with name and ID no.
     */
    protected function seniorPwdDiscounts(string $from, string $to, ?int $branchId = null): array
    {
        $invoices = Invoice::query()
            ->with(['partner:id,code,name', 'costCenter:id,code,name', 'lines'])
            ->whereIn('status', self::SOLD)
            ->where(function ($q) {
                $q->where('is_senior_pwd', true)
                    ->orWhereHas('lines', fn ($l) => $l->where('discount_type', 'senior_pwd'));
            })
            ->when($branchId, fn ($q) => $q->where('cost_center_id', $branchId))
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)
            ->orderBy('invoice_date')
            ->orderBy('invoice_no')
            ->get();

        $rows = $invoices->map(function (Invoice $i) {
            $seniorLines = $i->lines->where('discount_type', 'senior_pwd');
            $grossTag = $seniorLines->isNotEmpty()
                ? round($seniorLines->sum(fn ($l) => (float) $l->quantity * (float) $l->unit_price), 2)
                : round((float) $i->lines->sum(fn ($l) => (float) $l->quantity * (float) $l->unit_price), 2);
            $vatExempt = (float) $i->vat_exempt_sales > 0 ? round((float) $i->vat_exempt_sales, 2) : round((float) $i->subtotal, 2);
            $discount = (float) $i->senior_pwd_discount_total > 0 ? round((float) $i->senior_pwd_discount_total, 2) : round((float) $i->discount_amount, 2);
            $netDue = round($vatExempt - $discount, 2);
            if ($i->lines->contains(fn ($line) => isset($line->pricing_cents['category']))) {
                $discount = (float) $i->senior_pwd_discount_total;
                $netDue = (float) $i->total_amount;
            }

            return [
                'date' => $i->invoice_date?->toDateString(),
                'branch' => $i->costCenter?->name ?? '—',
                'invoice_no' => $i->bir_si_or_no ?: $i->invoice_no,
                'senior_name' => $i->senior_pwd_name ?: ($i->partner?->name ?? '—'),
                'senior_id_no' => $i->senior_pwd_id_no ?: '—',
                'gross_tag_price' => $grossTag,
                'vat_exempt_sales' => $vatExempt,
                'senior_discount' => $discount,
                'net_amount_due' => $netDue,
            ];
        })->values()->all();

        $totals = $this->sum($rows, ['gross_tag_price', 'vat_exempt_sales', 'senior_discount', 'net_amount_due']);

        return [
            'summary' => [
                ['label' => 'Senior / PWD discounts given', 'value' => $totals['senior_discount'], 'format' => 'currency'],
                ['label' => 'VAT-exempt sales', 'value' => $totals['vat_exempt_sales'], 'format' => 'currency'],
                ['label' => 'Net amount due', 'value' => $totals['net_amount_due'], 'format' => 'currency'],
                ['label' => 'Invoices', 'value' => count($rows), 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'branch', 'label' => 'Branch', 'format' => 'text'],
                ['key' => 'invoice_no', 'label' => 'Sales invoice no.', 'format' => 'text'],
                ['key' => 'senior_name', 'label' => 'Senior / PWD name', 'format' => 'text'],
                ['key' => 'senior_id_no', 'label' => 'Senior / PWD ID no.', 'format' => 'text'],
                ['key' => 'gross_tag_price', 'label' => 'Tag price (VAT-inc)', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'vat_exempt_sales', 'label' => 'VAT-exempt sales', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'senior_discount', 'label' => '20% Discount', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'net_amount_due', 'label' => 'Amount due', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['date' => 'Total', 'branch' => '', 'invoice_no' => '', 'senior_name' => '', 'senior_id_no' => '', ...$totals],
        ];
    }

    /**
     * Output VAT on sales less input VAT on supplier bills, per month.
     */
    protected function vatSummary(string $from, string $to, ?int $branchId = null): array
    {
        $month = fn (string $column) => DB::connection()->getDriverName() === 'sqlite'
            ? DB::raw("strftime('%Y-%m', {$column}) as month")
            : DB::raw("DATE_FORMAT({$column}, '%Y-%m') as month");

        $sales = Invoice::query()
            ->whereIn('status', self::SOLD)
            ->where('is_opening_balance', false)
            ->when($branchId, fn ($q) => $q->where('cost_center_id', $branchId))
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)
            ->select([
                $month('invoice_date'),
                DB::raw('SUM(CASE WHEN vat_amount > 0 THEN total_amount - vat_amount ELSE 0 END) as vatable'),
                DB::raw('SUM(CASE WHEN is_vat_exempt = 1 THEN total_amount ELSE 0 END) as exempt'),
                DB::raw('SUM(CASE WHEN vat_amount = 0 AND is_vat_exempt = 0 THEN total_amount ELSE 0 END) as non_vat'),
                DB::raw('SUM(vat_amount) as output_vat'),
            ])
            ->groupBy('month')
            ->get()
            ->keyBy('month');

        $purchases = Bill::query()
            ->whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->whereDate('bill_date', '>=', $from)->whereDate('bill_date', '<=', $to)
            ->select([
                $month('bill_date'),
                DB::raw('SUM(CASE WHEN vat_amount > 0 THEN subtotal ELSE 0 END) as vatable_purchases'),
                DB::raw('SUM(vat_amount) as input_vat'),
            ])
            ->groupBy('month')
            ->get()
            ->keyBy('month');

        $company = app(EntityContext::class)->current()?->code;
        if (! $branchId && in_array($company, ['JAM_OPTICUS', 'A_JAMORA'], true)) {
            foreach ($this->wholesaleTransfers($from, $to) as $transfer) {
                $key = substr($transfer['date'], 0, 7);
                if ($company === 'JAM_OPTICUS') {
                    $row = $sales->get($key) ?? (object) ['vatable' => 0, 'output_vat' => 0];
                    $row->vatable += $transfer['vatable_sales'];
                    $row->output_vat += $transfer['output_vat'];
                    $sales->put($key, $row);
                } elseif ($transfer['input_eligible']) {
                    $row = $purchases->get($key) ?? (object) ['vatable_purchases' => 0, 'input_vat' => 0];
                    $row->vatable_purchases += $transfer['vatable_sales'];
                    $row->input_vat += $transfer['output_vat'];
                    $purchases->put($key, $row);
                }
            }
        }

        $months = $sales->keys()->merge($purchases->keys())->unique()->sort()->values();
        $rows = $months->map(function (string $m) use ($sales, $purchases) {
            $output = round((float) ($sales[$m]->output_vat ?? 0), 2);
            $input = round((float) ($purchases[$m]->input_vat ?? 0), 2);

            return [
                'month' => Carbon::createFromFormat('Y-m', $m)->format('F Y'),
                'vatable_sales' => round((float) ($sales[$m]->vatable ?? 0), 2),
                'exempt_sales' => round((float) ($sales[$m]->exempt ?? 0), 2),
                'non_vat_sales' => round((float) ($sales[$m]->non_vat ?? 0), 2),
                'output_vat' => $output,
                'vatable_purchases' => round((float) ($purchases[$m]->vatable_purchases ?? 0), 2),
                'input_vat' => $input,
                'vat_payable' => round($output - $input, 2),
            ];
        })->all();

        $totals = $this->sum($rows, ['vatable_sales', 'exempt_sales', 'non_vat_sales', 'output_vat', 'vatable_purchases', 'input_vat', 'vat_payable']);
        $vatRegistered = app(EntityContext::class)->current()?->vatRegistered() ?? true;

        return [
            'summary' => [
                ['label' => 'Output VAT', 'value' => $totals['output_vat'], 'format' => 'currency'],
                ['label' => 'Input VAT', 'value' => $totals['input_vat'], 'format' => 'currency'],
                ['label' => 'VAT payable', 'value' => $totals['vat_payable'], 'format' => 'currency'],
                ['label' => 'VAT-exempt sales (senior / PWD)', 'value' => $totals['exempt_sales'], 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'month', 'label' => 'Month', 'format' => 'text'],
                ['key' => 'vatable_sales', 'label' => 'VATable sales', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'exempt_sales', 'label' => 'VAT-exempt sales', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'non_vat_sales', 'label' => 'Non-VAT sales', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'output_vat', 'label' => 'Output VAT', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'vatable_purchases', 'label' => 'VATable purchases', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'input_vat', 'label' => 'Input VAT', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'vat_payable', 'label' => 'VAT payable', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['month' => 'Total', ...$totals],
            'notes' => array_values(array_filter([
                $vatRegistered ? null : 'This entity is set up as non-VAT: its sales carry no output VAT.',
                'Supporting summary for the BIR VAT return (2550M/2550Q); it does not replace the filing.',
            ])),
        ];
    }

    /**
     * Section 9: List of tax withheld (BIR 2307) by payer on customer/payer collections.
     */
    protected function cwtByPayer(string $from, string $to, ?int $branchId = null): array
    {
        $receipts = CollectionReceipt::query()
            ->with(['partner:id,code,name,tin', 'costCenter:id,code,name', 'payments.invoice:id,invoice_no,bir_si_or_no'])
            ->where('status', 'posted')
            ->where('tax_withheld', '>', 0)
            ->when($branchId, fn ($q) => $q->where('cost_center_id', $branchId))
            ->whereDate('receipt_date', '>=', $from)->whereDate('receipt_date', '<=', $to)
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->get();

        $rows = $receipts->map(function (CollectionReceipt $r) {
            $invoices = $r->payments
                ->map(fn ($p) => $p->invoice?->bir_si_or_no ?: $p->invoice?->invoice_no)
                ->filter()
                ->unique()
                ->implode(', ');

            return [
                'date' => $r->receipt_date?->toDateString(),
                'branch' => $r->costCenter?->name ?? '—',
                'receipt_no' => $r->receipt_no,
                'payer' => $r->partner?->name ?? '—',
                'tin' => $r->partner?->tin ?: '—',
                'invoices' => $invoices ?: '—',
                'amount_received' => round((float) $r->amount_received, 2),
                'tax_withheld' => round((float) $r->tax_withheld, 2),
                'amount_applied' => round((float) $r->amount_applied, 2),
                'form_2307' => $r->bir_2307_received ? 'Received' : 'Pending',
            ];
        })->values()->all();

        $totals = $this->sum($rows, ['amount_received', 'tax_withheld', 'amount_applied']);
        $pendingCount = collect($rows)->where('form_2307', 'Pending')->count();

        return [
            'summary' => [
                ['label' => 'Total tax withheld (2307)', 'value' => $totals['tax_withheld'], 'format' => 'currency'],
                ['label' => 'Total applied to invoices', 'value' => $totals['amount_applied'], 'format' => 'currency'],
                ['label' => '2307 certificates received', 'value' => count($rows) - $pendingCount, 'format' => 'number'],
                ['label' => '2307 certificates pending', 'value' => $pendingCount, 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'branch', 'label' => 'Branch', 'format' => 'text'],
                ['key' => 'receipt_no', 'label' => 'Receipt no.', 'format' => 'text'],
                ['key' => 'payer', 'label' => 'Payer', 'format' => 'text'],
                ['key' => 'tin', 'label' => 'TIN', 'format' => 'text'],
                ['key' => 'invoices', 'label' => 'Invoice(s) paid', 'format' => 'text'],
                ['key' => 'amount_received', 'label' => 'Amount received', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'tax_withheld', 'label' => 'Tax withheld (2307)', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'amount_applied', 'label' => 'Amount applied', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'form_2307', 'label' => '2307 certificate', 'format' => 'text'],
            ],
            'rows' => $rows,
            'totals' => ['date' => 'Total', 'branch' => '', 'receipt_no' => '', 'payer' => '', 'tin' => '', 'invoices' => '', ...$totals, 'form_2307' => ''],
        ];
    }

    /**
     * Expanded withholding tax on supplier bills.
     */
    protected function withholding(string $from, string $to): array
    {
        $bills = Bill::query()
            ->with('vendor:id,name,tin,address')
            ->whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->where('ewt_amount', '>', 0)
            ->whereDate('bill_date', '>=', $from)->whereDate('bill_date', '<=', $to)
            ->orderBy('bill_date')
            ->get();

        $rows = $bills
            ->groupBy(fn (Bill $b) => $b->bill_date->year.'-Q'.WithholdingTax::quarter($b->bill_date).'|'.$b->vendor_id.'|'.$b->ewt_atc)
            ->map(function ($group) {
                $first = $group->first();
                $months = [1 => 0.0, 2 => 0.0, 3 => 0.0];
                foreach ($group as $bill) {
                    $months[(($bill->bill_date->month - 1) % 3) + 1] += (float) $bill->subtotal;
                }

                return [
                    'quarter' => 'Q'.WithholdingTax::quarter($first->bill_date).' '.$first->bill_date->year,
                    'supplier' => $first->vendor?->name ?? '—',
                    'tin' => $first->vendor?->tin ?: '—',
                    'address' => $first->vendor?->address ?: '—',
                    'atc' => (string) $first->ewt_atc,
                    'rate' => round((float) $first->ewt_rate * 100, 2).'%',
                    'month_1' => round($months[1], 2),
                    'month_2' => round($months[2], 2),
                    'month_3' => round($months[3], 2),
                    'income_payments' => round(array_sum($months), 2),
                    'tax_withheld' => round((float) $group->sum('ewt_amount'), 2),
                    'bills' => $group->count(),
                ];
            })
            ->sortBy([['quarter', 'asc'], ['supplier', 'asc'], ['atc', 'asc']])
            ->values()
            ->all();

        $totals = $this->sum($rows, ['month_1', 'month_2', 'month_3', 'income_payments', 'tax_withheld', 'bills']);
        $missingTin = collect($rows)->where('tin', '—')->pluck('supplier')->unique()->values();

        return [
            'summary' => [
                ['label' => 'Tax withheld', 'value' => $totals['tax_withheld'], 'format' => 'currency'],
                ['label' => 'Income payments', 'value' => $totals['income_payments'], 'format' => 'currency'],
                ['label' => 'Suppliers', 'value' => collect($rows)->pluck('supplier')->unique()->count(), 'format' => 'number'],
                ['label' => 'Bills with EWT', 'value' => $totals['bills'], 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'quarter', 'label' => 'Quarter', 'format' => 'text'],
                ['key' => 'supplier', 'label' => 'Supplier (payee)', 'format' => 'text'],
                ['key' => 'tin', 'label' => 'TIN', 'format' => 'text'],
                ['key' => 'address', 'label' => 'Address', 'format' => 'text'],
                ['key' => 'atc', 'label' => 'ATC', 'format' => 'text'],
                ['key' => 'rate', 'label' => 'Rate', 'format' => 'text', 'align' => 'right'],
                ['key' => 'month_1', 'label' => '1st month', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'month_2', 'label' => '2nd month', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'month_3', 'label' => '3rd month', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'income_payments', 'label' => 'Total income payments', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'tax_withheld', 'label' => 'Tax withheld', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['quarter' => 'Total', 'supplier' => '', 'tin' => '', 'address' => '', 'atc' => '', 'rate' => '', ...$totals],
            'notes' => array_values(array_filter([
                'Each row is one BIR Form 2307 line: issue the form to the supplier for the quarter. Totals support the 1601-EQ and its QAP; this does not replace the filing.',
                'Pick a date range of whole quarters so every month lands in the right column.',
                $missingTin->isNotEmpty() ? 'Add the TIN of '.$missingTin->implode(', ').' in Libraries › Vendors before issuing the 2307.' : null,
            ])),
        ];
    }

    /**
     * Cost of goods sold and stock write-offs by stock type.
     */
    protected function cogs(string $from, string $to, ?int $branchId = null): array
    {
        $movements = InventoryMovement::query()
            ->whereIn('movement_type', ['sales_issue', 'write_off'])
            ->where('review_status', '!=', 'reversed')
            ->where('accounting_link_type', '!=', 'unbooked')
            ->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $to)
            ->select([
                DB::raw("COALESCE(stock_type, 'other') as stock_type"),
                DB::raw("SUM(CASE WHEN movement_type = 'sales_issue' THEN -quantity ELSE 0 END) as sold_qty"),
                DB::raw("SUM(CASE WHEN movement_type = 'sales_issue' THEN total_cost ELSE 0 END) as cogs"),
                DB::raw("SUM(CASE WHEN movement_type = 'sales_issue' AND total_cost = 0 THEN -quantity ELSE 0 END) as uncosted"),
                DB::raw("SUM(CASE WHEN movement_type = 'write_off' THEN -quantity ELSE 0 END) as written_off_qty"),
                DB::raw("SUM(CASE WHEN movement_type = 'write_off' THEN total_cost ELSE 0 END) as written_off"),
            ])
            ->groupBy(DB::raw("COALESCE(stock_type, 'other')"))
            ->orderBy('stock_type')
            ->get();

        $rows = $movements->map(fn ($r) => [
            'stock_type' => ucfirst((string) $r->stock_type),
            'sold_qty' => (int) $r->sold_qty,
            'cogs' => round((float) $r->cogs, 2),
            'uncosted' => (int) $r->uncosted,
            'written_off_qty' => (int) $r->written_off_qty,
            'written_off' => round((float) $r->written_off, 2),
        ])->all();

        $totals = $this->sum($rows, ['sold_qty', 'cogs', 'uncosted', 'written_off_qty', 'written_off']);
        $ledgerCogs = array_sum(array_map(fn ($code) => $this->ledgerMovement($code, $from, $to, $branchId), ['5000', '5010', '5011', '5012', '5013']));
        $ledgerLosses = $this->ledgerMovement('5040', $from, $to, $branchId);

        return [
            'summary' => [
                ['label' => 'Cost of goods sold (5000, 5010–5013)', 'value' => $ledgerCogs, 'format' => 'currency'],
                ['label' => 'Write-offs (ledger 5040)', 'value' => $ledgerLosses, 'format' => 'currency'],
                ['label' => 'Items sold', 'value' => $totals['sold_qty'], 'format' => 'number'],
                ['label' => 'Sold without a cost', 'value' => $totals['uncosted'], 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'stock_type', 'label' => 'Stock type', 'format' => 'text'],
                ['key' => 'sold_qty', 'label' => 'Items sold', 'format' => 'number', 'align' => 'right'],
                ['key' => 'cogs', 'label' => 'Cost of goods sold', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'uncosted', 'label' => 'Without cost', 'format' => 'number', 'align' => 'right'],
                ['key' => 'written_off_qty', 'label' => 'Written off', 'format' => 'number', 'align' => 'right'],
                ['key' => 'written_off', 'label' => 'Write-off cost', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['stock_type' => 'Total', ...$totals],
            'notes' => array_values(array_filter([
                abs($ledgerCogs - $totals['cogs']) >= 0.01
                    ? 'The ledger differs from the stock postings by '.number_format($ledgerCogs - $totals['cogs'], 2).' — usually manual cost-of-sales journals.'
                    : null,
                $totals['uncosted'] > 0 ? 'Items sold without a decodable cost in the optical POS have no cost of goods sold; see Inventory → Needs review.' : null,
            ])),
        ];
    }

    /**
     * Money received in the period by payment method.
     */
    protected function collections(string $from, string $to, ?int $branchId = null): array
    {
        $deposits = CustomerDeposit::query()
            ->where('status', '!=', 'void')
            ->whereDate('deposit_date', '>=', $from)->whereDate('deposit_date', '<=', $to)
            ->select([
                DB::raw("COALESCE(payment_method, 'cash') as method"),
                DB::raw("CASE WHEN source_system = 'optical' THEN 'Optical POS payments' ELSE 'Customer deposits' END as source"),
                DB::raw('COUNT(*) as receipts'),
                DB::raw('SUM(amount) as amount'),
            ])
            ->groupBy(DB::raw("COALESCE(payment_method, 'cash')"), DB::raw("CASE WHEN source_system = 'optical' THEN 'Optical POS payments' ELSE 'Customer deposits' END"))
            ->get();

        $payments = InvoicePayment::query()
            ->leftJoin('collection_receipts', 'collection_receipts.id', '=', 'invoice_payments.collection_receipt_id')
            ->where('invoice_payments.entity_id', app(EntityContext::class)->id())
            ->whereNotIn('invoice_payments.payment_method', ['deposit', 'intercompany'])
            ->when($branchId, fn ($q) => $q->where('collection_receipts.cost_center_id', $branchId))
            ->whereDate('invoice_payments.paid_date', '>=', $from)->whereDate('invoice_payments.paid_date', '<=', $to)
            ->select([
                'invoice_payments.payment_method as method',
                DB::raw("'Invoice collections' as source"),
                DB::raw('COUNT(*) as receipts'),
                DB::raw('SUM(invoice_payments.amount - COALESCE(invoice_payments.tax_withheld, 0)) as amount'),
            ])
            ->groupBy('invoice_payments.payment_method')
            ->get();

        $rows = ($branchId ? $payments : $deposits->concat($payments))
            ->map(fn ($r) => [
                'method' => self::METHOD_LABELS[$r->method] ?? ucfirst(str_replace('_', ' ', (string) $r->method)),
                'source' => $r->source,
                'receipts' => (int) $r->receipts,
                'amount' => round((float) $r->amount, 2),
            ])
            ->sortBy([['method', 'asc'], ['source', 'asc']])
            ->values()
            ->all();

        $totals = $this->sum($rows, ['receipts', 'amount']);
        $byMethod = collect($rows)->groupBy('method')->map(fn ($g) => round($g->sum('amount'), 2))->sortDesc();

        return [
            'summary' => [
                ['label' => 'Total collected', 'value' => $totals['amount'], 'format' => 'currency'],
                ...$byMethod->take(3)->map(fn ($v, $k) => ['label' => $k, 'value' => $v, 'format' => 'currency'])->values()->all(),
            ],
            'columns' => [
                ['key' => 'method', 'label' => 'Payment method', 'format' => 'text'],
                ['key' => 'source', 'label' => 'Recorded as', 'format' => 'text'],
                ['key' => 'receipts', 'label' => 'Receipts', 'format' => 'number', 'align' => 'right'],
                ['key' => 'amount', 'label' => 'Amount', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['method' => 'Total', 'source' => '', ...$totals],
            'notes' => ['Cash and cheques sit in their holding accounts until deposited through Daily Closing; Card and GCash sit in clearing until credited to the bank.'],
        ];
    }

    /**
     * Section 5.1 & 9: Daily closing report per branch.
     */
    protected function dailyClosings(string $from, string $to, ?int $branchId = null): array
    {
        $closings = DailyClosing::query()
            ->with(['costCenter:id,code,name', 'deposits', 'preparedByUser:id,name', 'approvedByUser:id,name'])
            ->where('status', '!=', 'void')
            ->when($branchId, fn ($q) => $q->where('cost_center_id', $branchId))
            ->whereDate('closing_date', '>=', $from)->whereDate('closing_date', '<=', $to)
            ->orderBy('closing_date')
            ->orderBy('id')
            ->get();

        $rows = $closings->map(fn (DailyClosing $c) => [
            'date' => $c->closing_date?->toDateString(),
            'report_no' => $c->report_no,
            'branch' => $c->costCenter?->name ?? '—',
            'cash_collected' => round((float) $c->cash_collected, 2),
            'cash_counted' => round((float) $c->cash_counted, 2),
            'short_over' => round((float) $c->short_over, 2),
            'cheque_collected' => round((float) $c->cheque_collected + (float) $c->pdc_collected, 2),
            'card_gcash' => round((float) $c->card_collected + (float) $c->gcash_collected, 2),
            'deposited' => round((float) $c->deposits->sum('amount'), 2),
            'prepared_by' => $c->preparedByUser?->name ?? '—',
            'approved_by' => $c->approvedByUser?->name ?? '—',
        ])->values()->all();

        $totals = $this->sum($rows, ['cash_collected', 'cash_counted', 'short_over', 'cheque_collected', 'card_gcash', 'deposited']);

        return [
            'summary' => [
                ['label' => 'Cash collected', 'value' => $totals['cash_collected'], 'format' => 'currency'],
                ['label' => 'Cash counted', 'value' => $totals['cash_counted'], 'format' => 'currency'],
                ['label' => 'Net short / over', 'value' => $totals['short_over'], 'format' => 'currency'],
                ['label' => 'Deposited to bank', 'value' => $totals['deposited'], 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'report_no', 'label' => 'Report no.', 'format' => 'text'],
                ['key' => 'branch', 'label' => 'Branch', 'format' => 'text'],
                ['key' => 'cash_collected', 'label' => 'Cash collected', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'cash_counted', 'label' => 'Cash counted', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'short_over', 'label' => 'Short / over', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'cheque_collected', 'label' => 'Cheques & PDC', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'card_gcash', 'label' => 'Card & GCash', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'deposited', 'label' => 'Deposited', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'prepared_by', 'label' => 'Prepared by', 'format' => 'text'],
                ['key' => 'approved_by', 'label' => 'Approved by', 'format' => 'text'],
            ],
            'rows' => $rows,
            'totals' => ['date' => 'Total', 'report_no' => '', 'branch' => '', ...$totals, 'prepared_by' => '', 'approved_by' => ''],
        ];
    }

    /**
     * Section 9: List of cheques and post-dated cheques on hand as of a date.
     */
    protected function chequesOnHand(string $asOf, ?int $branchId = null): array
    {
        $cheques = CollectionReceipt::query()
            ->with(['partner:id,code,name', 'costCenter:id,code,name'])
            ->where('status', 'posted')
            ->whereIn('payment_method', ['cheque', 'check', 'pdc'])
            ->whereIn('cheque_status', ['on_hand', 'matured'])
            ->when($branchId, fn ($q) => $q->where('cost_center_id', $branchId))
            ->whereDate('receipt_date', '<=', $asOf)
            ->orderBy('cheque_date')
            ->orderBy('id')
            ->get();

        $rows = $cheques->map(fn (CollectionReceipt $c) => [
            'receipt_date' => $c->receipt_date?->toDateString(),
            'branch' => $c->costCenter?->name ?? '—',
            'receipt_no' => $c->receipt_no,
            'customer' => $c->partner?->name ?? '—',
            'mode' => self::METHOD_LABELS[$c->payment_method] ?? $c->payment_method,
            'cheque_no' => $c->reference ?: '—',
            'cheque_bank' => $c->cheque_bank ?: '—',
            'cheque_date' => $c->cheque_date?->toDateString() ?: '—',
            'status' => ucfirst(str_replace('_', ' ', (string) $c->cheque_status)),
            'amount' => round((float) $c->amount_received, 2),
        ])->values()->all();

        $totals = $this->sum($rows, ['amount']);
        $datedSum = round((float) $cheques->whereIn('payment_method', ['cheque', 'check'])->sum('amount_received') + (float) $cheques->where('payment_method', 'pdc')->where('cheque_status', 'matured')->sum('amount_received'), 2);
        $pdcSum = round((float) $cheques->where('payment_method', 'pdc')->where('cheque_status', 'on_hand')->sum('amount_received'), 2);

        return [
            'summary' => [
                ['label' => 'Total cheques & PDCs on hand', 'value' => $totals['amount'], 'format' => 'currency'],
                ['label' => 'Cheques on hand (ready to deposit)', 'value' => $datedSum, 'format' => 'currency'],
                ['label' => 'Post-dated cheques on hand', 'value' => $pdcSum, 'format' => 'currency'],
                ['label' => 'Count', 'value' => count($rows), 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'receipt_date', 'label' => 'Date received', 'format' => 'date'],
                ['key' => 'branch', 'label' => 'Branch', 'format' => 'text'],
                ['key' => 'receipt_no', 'label' => 'Receipt no.', 'format' => 'text'],
                ['key' => 'customer', 'label' => 'Received from', 'format' => 'text'],
                ['key' => 'mode', 'label' => 'Type', 'format' => 'text'],
                ['key' => 'cheque_no', 'label' => 'Cheque no.', 'format' => 'text'],
                ['key' => 'cheque_bank', 'label' => 'Bank', 'format' => 'text'],
                ['key' => 'cheque_date', 'label' => 'Cheque date', 'format' => 'date'],
                ['key' => 'status', 'label' => 'Status', 'format' => 'text'],
                ['key' => 'amount', 'label' => 'Amount', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['receipt_date' => 'Total', 'branch' => '', 'receipt_no' => '', 'customer' => '', 'mode' => '', 'cheque_no' => '', 'cheque_bank' => '', 'cheque_date' => '', 'status' => '', ...$totals],
        ];
    }

    /**
     * Section 9: Customer & Payer Statements of Account.
     */
    protected function customerStatement(string $from, string $to, ?int $branchId = null, ?int $partnerId = null): array
    {
        $receivables = InvoiceReceivable::query()
            ->with(['invoice.costCenter:id,code,name', 'invoice.partner:id,code,name', 'partner:id,code,name'])
            ->where('status', '!=', 'void')
            ->whereHas('invoice', fn ($q) => $q->whereIn('status', self::SOLD)
                ->when($branchId, fn ($b) => $b->where('cost_center_id', $branchId))
                ->whereDate('invoice_date', '>=', $from)
                ->whereDate('invoice_date', '<=', $to))
            ->when($partnerId, fn ($q) => $q->where('partner_id', $partnerId))
            ->orderBy('id')
            ->get();

        $rows = $receivables->map(fn (InvoiceReceivable $r) => [
            'date' => $r->invoice?->invoice_date?->toDateString(),
            'branch' => $r->invoice?->costCenter?->name ?? '—',
            'customer_payer' => $r->partner?->name ?? '—',
            'role' => ucfirst((string) $r->role),
            'invoice_no' => $r->invoice?->bir_si_or_no ?: $r->invoice?->invoice_no,
            'patient' => $r->invoice?->partner?->name ?? '—',
            'amount_billed' => round((float) $r->amount_billed, 2),
            'amount_paid' => round((float) $r->amount_paid, 2),
            'balance_due' => round((float) $r->balance_due, 2),
        ])->values()->all();

        if (! $branchId) {
            foreach (ClinicTradeBalances::documents('ar', $to) as $doc) {
                if ($doc['doc_date'] < $from || ($partnerId && $doc['party_id'] !== $partnerId)) {
                    continue;
                }
                $rows[] = [
                    'date' => $doc['doc_date'], 'branch' => $doc['branch'], 'customer_payer' => $doc['party_name'],
                    'role' => 'Customer', 'invoice_no' => $doc['external_ref'] ?: $doc['number'], 'patient' => $doc['number'],
                    'amount_billed' => $doc['total'], 'amount_paid' => $doc['paid_as_of'],
                    'balance_due' => round($doc['total'] - $doc['paid_as_of'], 2),
                ];
            }
        }
        $totals = $this->sum($rows, ['amount_billed', 'amount_paid', 'balance_due']);

        return [
            'summary' => [
                ['label' => 'Total billed', 'value' => $totals['amount_billed'], 'format' => 'currency'],
                ['label' => 'Total collected / applied', 'value' => $totals['amount_paid'], 'format' => 'currency'],
                ['label' => 'Balance due', 'value' => $totals['balance_due'], 'format' => 'currency'],
                ['label' => 'Statement lines', 'value' => count($rows), 'format' => 'number'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'branch', 'label' => 'Branch', 'format' => 'text'],
                ['key' => 'customer_payer', 'label' => 'Customer / Payer', 'format' => 'text'],
                ['key' => 'role', 'label' => 'Role', 'format' => 'text'],
                ['key' => 'invoice_no', 'label' => 'Sales invoice no.', 'format' => 'text'],
                ['key' => 'patient', 'label' => 'Patient', 'format' => 'text'],
                ['key' => 'amount_billed', 'label' => 'Billed', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'amount_paid', 'label' => 'Paid / Applied', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'balance_due', 'label' => 'Balance', 'format' => 'currency', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['date' => 'Total', 'branch' => '', 'customer_payer' => '', 'role' => '', 'invoice_no' => '', 'patient' => '', ...$totals],
        ];
    }

    /**
     * Deposits still held for customers at the as-of date.
     */
    protected function deposits(string $asOf): array
    {
        $deposits = CustomerDeposit::query()
            ->with('partner:id,code,name')
            ->where('status', '!=', 'void')
            ->whereDate('deposit_date', '<=', $asOf)
            ->orderBy('deposit_date')
            ->get();

        $applied = InvoicePayment::query()
            ->withoutGlobalScope('entity')
            ->whereIn('customer_deposit_id', $deposits->pluck('id'))
            ->whereDate('paid_date', '<=', $asOf)
            ->groupBy('customer_deposit_id')
            ->selectRaw('customer_deposit_id, SUM(amount) as applied')
            ->get()
            ->pluck('applied', 'customer_deposit_id');

        $asOfDate = Carbon::parse($asOf);
        $rows = $deposits
            ->map(function (CustomerDeposit $d) use ($applied, $asOfDate) {
                $used = round((float) ($applied[$d->id] ?? 0), 2);
                $outstanding = round((float) $d->amount - $used, 2);

                return [
                    'date' => $d->deposit_date->toDateString(),
                    'customer' => $d->partner?->name ?? '—',
                    'reference' => $d->reference,
                    'method' => self::METHOD_LABELS[$d->payment_method ?? ''] ?? $d->payment_method,
                    'source' => $d->source_system === 'optical' ? 'Optical POS' : 'Recorded here',
                    'amount' => round((float) $d->amount, 2),
                    'applied' => $used,
                    'outstanding' => $outstanding,
                    'age_days' => (int) $d->deposit_date->diffInDays($asOfDate),
                ];
            })
            ->filter(fn (array $r) => $r['outstanding'] > 0.004)
            ->values()
            ->all();

        $totals = $this->sum($rows, ['amount', 'applied', 'outstanding']);
        $liability = $this->ledgerBalance('2110', $asOf);

        return [
            'summary' => [
                ['label' => 'Deposits held', 'value' => $totals['outstanding'], 'format' => 'currency'],
                ['label' => 'Customer Deposits ledger (2110)', 'value' => $liability, 'format' => 'currency'],
                ['label' => 'Open deposits', 'value' => count($rows), 'format' => 'number'],
                ['label' => 'Older than 30 days', 'value' => collect($rows)->where('age_days', '>', 30)->sum('outstanding'), 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Received', 'format' => 'date'],
                ['key' => 'customer', 'label' => 'Customer', 'format' => 'text'],
                ['key' => 'reference', 'label' => 'Reference', 'format' => 'text'],
                ['key' => 'method', 'label' => 'Method', 'format' => 'text'],
                ['key' => 'source', 'label' => 'Source', 'format' => 'text'],
                ['key' => 'amount', 'label' => 'Amount', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'applied', 'label' => 'Applied', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'outstanding', 'label' => 'Held', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'age_days', 'label' => 'Days', 'format' => 'number', 'align' => 'right'],
            ],
            'rows' => $rows,
            'totals' => ['date' => 'Total', 'customer' => '', 'reference' => '', 'method' => '', 'source' => '', ...$totals, 'age_days' => null],
            'notes' => array_values(array_filter([
                abs($liability - $totals['outstanding']) >= 0.01
                    ? 'The 2110 ledger balance differs from the deposits held by '.number_format($liability - $totals['outstanding'], 2).' (e.g. deposits carried in through opening balances or manual journals).'
                    : null,
            ])),
        ];
    }

    /**
     * Section 9: Bank ledger per bank account with opening balance, deposits, withdrawals, running balance, and cleared status.
     */
    protected function bankLedger(string $from, string $to, ?int $bankAccountId = null): array
    {
        $entityId = app(EntityContext::class)->id();
        $bankIds = BankAccount::query()->active()->pluck('id')->all();
        $selectedBank = $bankAccountId ? BankAccount::query()->active()->find($bankAccountId) : null;
        $targetIds = $selectedBank ? [$selectedBank->id] : $bankIds;

        $baseQuery = fn () => BankTransaction::query()
            ->where('entity_id', $entityId)
            ->when($targetIds !== [], fn ($q) => $q->whereIn('bank_account_id', $targetIds), fn ($q) => $q->whereRaw('1 = 0'));

        $openingIn = (float) ($baseQuery)()->whereDate('txn_date', '<', $from)->where('direction', 'in')->sum('amount');
        $openingOut = (float) ($baseQuery)()->whereDate('txn_date', '<', $from)->where('direction', 'out')->sum('amount');
        $opening = round($openingIn - $openingOut, 2);

        $txns = ($baseQuery)()
            ->with('bankAccount:id,code,name,bank_name')
            ->whereDate('txn_date', '>=', $from)
            ->whereDate('txn_date', '<=', $to)
            ->orderBy('txn_date')
            ->orderBy('id')
            ->get();

        $running = $opening;
        $totalIn = 0.0;
        $totalOut = 0.0;
        $unclearedCount = 0;

        $rows = [[
            'date' => $from,
            'bank' => $selectedBank ? "{$selectedBank->code} · {$selectedBank->name}" : 'All accounts',
            'reference' => '',
            'description' => 'Balance brought forward',
            'deposit' => null,
            'withdrawal' => null,
            'balance' => $opening,
            'status' => '',
        ]];

        foreach ($txns as $t) {
            $amt = round((float) $t->amount, 2);
            $isIn = $t->direction === 'in';
            if ($isIn) {
                $totalIn = round($totalIn + $amt, 2);
                $running = round($running + $amt, 2);
            } else {
                $totalOut = round($totalOut + $amt, 2);
                $running = round($running - $amt, 2);
            }
            if (! $t->is_cleared) {
                $unclearedCount++;
            }

            $rows[] = [
                'date' => $t->txn_date?->toDateString(),
                'bank' => $t->bankAccount ? "{$t->bankAccount->code} · {$t->bankAccount->name}" : '—',
                'reference' => $t->reference ?? '—',
                'description' => $t->description ?? '—',
                'deposit' => $isIn ? $amt : null,
                'withdrawal' => $isIn ? null : $amt,
                'balance' => $running,
                'status' => $t->is_cleared ? 'Cleared' : 'Uncleared',
            ];
        }

        return [
            'summary' => [
                ['label' => 'Opening balance', 'value' => $opening, 'format' => 'currency'],
                ['label' => 'Total deposits', 'value' => $totalIn, 'format' => 'currency'],
                ['label' => 'Total withdrawals', 'value' => $totalOut, 'format' => 'currency'],
                ['label' => 'Closing balance', 'value' => $running, 'format' => 'currency'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'format' => 'date'],
                ['key' => 'bank', 'label' => 'Bank account', 'format' => 'text'],
                ['key' => 'reference', 'label' => 'Reference', 'format' => 'text'],
                ['key' => 'description', 'label' => 'Description', 'format' => 'text'],
                ['key' => 'deposit', 'label' => 'Deposit (Dr)', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'withdrawal', 'label' => 'Withdrawal (Cr)', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'balance', 'label' => 'Running balance', 'format' => 'currency', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Reconciliation', 'format' => 'text'],
            ],
            'rows' => $rows,
            'totals' => [
                'date' => 'Total',
                'bank' => '',
                'reference' => '',
                'description' => "{$txns->count()} transaction(s) ({$unclearedCount} uncleared)",
                'deposit' => $totalIn,
                'withdrawal' => $totalOut,
                'balance' => $running,
                'status' => '',
            ],
            'notes' => array_values(array_filter([
                $selectedBank ? "Showing ledger for {$selectedBank->code} · {$selectedBank->name} ({$selectedBank->bank_name})." : 'Showing combined bank register across all active bank accounts of this company. Pick a specific bank account above for a single-account ledger.',
            ])),
        ];
    }

    /** Net debit movement of an account in the period (expenses are positive). */
    protected function ledgerMovement(string $code, string $from, string $to, ?int $branchId = null): float
    {
        $account = Account::query()->where('code', $code)->first();
        if (! $account) {
            return 0.0;
        }

        return round((float) JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $account->id)
            ->when($branchId, fn ($q) => $q->where('journal_entry_lines.cost_center_id', $branchId))
            ->whereIn('journal_entries.status', JournalEntry::LEDGER_STATUSES)
            ->whereNull('journal_entries.deleted_at')
            ->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->sum(DB::raw('journal_entry_lines.debit - journal_entry_lines.credit')), 2);
    }

    /** Credit balance of a liability account up to a date. */
    protected function ledgerBalance(string $code, string $asOf): float
    {
        $account = Account::query()->where('code', $code)->first();
        if (! $account) {
            return 0.0;
        }

        return round((float) JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $account->id)
            ->whereIn('journal_entries.status', JournalEntry::LEDGER_STATUSES)
            ->whereNull('journal_entries.deleted_at')
            ->whereDate('journal_entries.entry_date', '<=', $asOf)
            ->sum(DB::raw('journal_entry_lines.credit - journal_entry_lines.debit')), 2);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $keys
     * @return array<string, float|int>
     */
    protected function sum(array $rows, array $keys): array
    {
        $totals = [];
        foreach ($keys as $key) {
            $value = array_sum(array_column($rows, $key));
            $totals[$key] = is_int($value) ? $value : round((float) $value, 2);
        }

        return $totals;
    }
}
