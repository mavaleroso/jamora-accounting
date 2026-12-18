<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\PayrollAdjustment;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollService;
use App\Services\Payroll\PayslipPresenter;
use App\Support\EntityContext;
use App\Support\SystemSettings;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll: pay periods of a year with their run status, and the run workspace
 * (register, pre-approval checks, adjustments, remittances, approval / posting / release).
 */
class PayrollRunsController extends Controller
{
    public function __construct(protected PayrollService $payrollService) {}

    public function index(Request $request): Response
    {
        $year = $request->integer('year') ?: (int) now()->year;

        $periods = PayrollPeriod::query()
            ->with('activeRun')
            ->whereYear('start_date', $year)
            ->orderBy('start_date')
            ->get();

        $released = PayrollRun::query()
            ->whereIn('status', PayrollRun::RELEASED_STATUSES)
            ->whereHas('period', fn ($q) => $q->whereYear('start_date', $year))
            ->pluck('id');
        $ytd = Payslip::query()->whereIn('payroll_run_id', $released);
        $sum = fn (string ...$cols) => round(collect($cols)->sum(fn ($c) => (float) (clone $ytd)->sum($c)), 2);

        $today = Carbon::today();
        $next = $periods->first(fn (PayrollPeriod $p) => ! in_array($p->activeRun?->status, [PayrollRun::STATUS_POSTED, PayrollRun::STATUS_PAID], true));

        return Inertia::render('payroll/runs/page', [
            'year' => $year,
            'years' => PayrollPeriod::query()->get(['start_date'])->toBase()->map(fn (PayrollPeriod $p) => $p->start_date->year)
                ->push($year)->push((int) now()->year)->unique()->sortDesc()->values(),
            'periods' => $periods->map(fn (PayrollPeriod $p) => [
                ...$p->only(['id', 'code', 'frequency', 'status']),
                'start_date' => $p->start_date->toDateString(),
                'end_date' => $p->end_date->toDateString(),
                'pay_date' => $p->pay_date?->toDateString(),
                'run' => $p->activeRun ? [
                    ...$p->activeRun->only(['id', 'run_no', 'status', 'headcount']),
                    'gross_total' => (float) $p->activeRun->gross_total,
                    'net_total' => (float) $p->activeRun->net_total,
                    'employer_total' => (float) $p->activeRun->employer_total,
                    'issues' => collect($p->activeRun->warnings ?? [])->whereIn('level', ['warning', 'error'])->sum('count'),
                ] : null,
            ]),
            'ytd' => [
                'gross' => $sum('gross_pay'),
                'net' => $sum('net_pay'),
                'withholding_tax' => $sum('withholding_tax'),
                'employee_contributions' => $sum('sss', 'sss_mpf', 'philhealth', 'pagibig'),
                'employer_contributions' => $sum('sss_er', 'sss_mpf_er', 'sss_ec', 'philhealth_er', 'pagibig_er'),
                'thirteenth_month' => $sum('thirteenth_month_accrual'),
                'runs' => $released->count(),
            ],
            'next' => $next ? ['id' => $next->id, 'code' => $next->code, 'pay_date' => $next->pay_date?->toDateString(), 'end_date' => $next->end_date->toDateString(), 'run_id' => $next->activeRun?->id, 'status' => $next->activeRun?->status] : null,
            'activeEmployees' => Employee::query()->where('is_active', true)->where('employment_status', 'active')->count(),
            'policy' => [
                'contributionSchedule' => app(SystemSettings::class)->payrollContributionSchedule(),
                'philhealthMode' => app(SystemSettings::class)->payrollPhilhealthMode(),
                'minimumWage' => (float) config('people.payroll.minimum_wage_daily'),
                'daysPerYear' => (int) config('people.timekeeping.days_per_year'),
                'payDays' => config('people.payroll.pay_days'),
            ],
            'today' => $today->toDateString(),
        ]);
    }

    public function show(PayrollRun $payrollRun): Response|RedirectResponse
    {
        if (! $this->belongsToCurrentEntity($payrollRun)) {
            return redirect()->route('payroll.runs.index');
        }

        $run = $payrollRun->load([
            'period', 'computer:id,firstname,lastname', 'approver:id,firstname,lastname', 'poster:id,firstname,lastname',
            'payer:id,firstname,lastname', 'journalEntry:id,entry_no,status', 'paymentJournalEntry:id,entry_no,status',
        ]);

        $payslips = $run->payslips()
            ->with('employee:id,employee_code,firstname,middlename,lastname,avatar,position,department,pay_type,basic_pay,bank_name,bank_account_no,tin,sss_number,philhealth_number,pagibig_number,is_timekeeping_exempt')
            ->get()
            ->sortBy(fn (Payslip $p) => $p->employee?->lastname.' '.$p->employee?->firstname)
            ->values();

        $name = fn ($u) => $u ? trim("{$u->firstname} {$u->lastname}") : null;
        $col = fn (string ...$c) => round(collect($c)->sum(fn ($x) => (float) $payslips->sum($x)), 2);
        $charges = $this->chargeBanks($run);

        return Inertia::render('payroll/runs/show', [
            'run' => [
                ...$run->only(['id', 'run_no', 'status', 'headcount', 'notes']),
                'gross_total' => (float) $run->gross_total,
                'deduction_total' => (float) $run->deduction_total,
                'net_total' => (float) $run->net_total,
                'employer_total' => (float) $run->employer_total,
                'period' => [
                    ...$run->period->only(['id', 'code', 'frequency', 'status']),
                    'start_date' => $run->period->start_date->toDateString(),
                    'end_date' => $run->period->end_date->toDateString(),
                    'pay_date' => $run->period->pay_date?->toDateString(),
                    'second_cutoff' => $run->period->isSecondCutoff(),
                ],
                'timeline' => [
                    'computed' => ['at' => $run->computed_at?->toIso8601String(), 'by' => $name($run->computer)],
                    'approved' => ['at' => $run->approved_at?->toIso8601String(), 'by' => $name($run->approver)],
                    'posted' => ['at' => $run->posted_at?->toIso8601String(), 'by' => $name($run->poster), 'entry' => $run->journalEntry?->only(['id', 'entry_no', 'status'])],
                    'paid' => ['at' => $run->paid_at?->toIso8601String(), 'by' => $name($run->payer), 'on' => $run->paid_on?->toDateString(), 'bank' => $charges->filter()->unique('id')->pluck('name')->join(', ') ?: null, 'entry' => $run->paymentJournalEntry?->only(['id', 'entry_no', 'status'])],
                ],
                'contribution_share' => app(PayrollCalculator::class)->contributionShare($run->period),
            ],
            'checks' => $run->isDraft() ? $this->payrollService->preflight($run) : ($run->warnings ?? []),
            // Each payslip with the company bank it is charged to: the employee's preset until released, then fixed.
            'payslips' => $payslips->map(fn (Payslip $p) => [...PayslipPresenter::present($p), 'charge_bank_account_id' => $charges[$p->id]?->id]),
            'totals' => [
                'basic_pay' => $col('basic_pay'),
                'deductions_from_basic' => $col('absences', 'tardiness', 'unpaid_leave'),
                'ot_pay' => $col('ot_pay'),
                'holiday_pay' => $col('holiday_pay', 'night_diff_pay'),
                'allowances' => $col('taxable_allowances', 'non_taxable_allowances'),
                'gross_pay' => $col('gross_pay'),
                'contributions' => $col('sss', 'sss_mpf', 'philhealth', 'pagibig'),
                'withholding_tax' => $col('withholding_tax'),
                'other_deductions' => $col('other_deductions'),
                'benefit_deductions' => $col('benefit_deductions'),
                'net_pay' => $col('net_pay'),
                'employer' => $col('sss_er', 'sss_mpf_er', 'sss_ec', 'philhealth_er', 'pagibig_er'),
                'employer_benefits' => $col('employer_benefits'),
                'thirteenth_month' => $col('thirteenth_month_accrual'),
            ],
            'remittances' => array_values(array_filter([
                ['agency' => 'SSS', 'form' => 'R-5 / PRN · R-3 collection list', 'employee' => $col('sss', 'sss_mpf'), 'employer' => $col('sss_er', 'sss_mpf_er'), 'ec' => $col('sss_ec')],
                ['agency' => 'PhilHealth', 'form' => 'RF-1 / EPRS', 'employee' => $col('philhealth'), 'employer' => $col('philhealth_er'), 'ec' => 0],
                ['agency' => 'Pag-IBIG', 'form' => 'MCRF', 'employee' => $col('pagibig'), 'employer' => $col('pagibig_er'), 'ec' => 0],
                ['agency' => 'BIR', 'form' => '1601-C (withholding tax on compensation)', 'employee' => $col('withholding_tax'), 'employer' => 0, 'ec' => 0],
                ['agency' => 'Benefits', 'form' => 'Provider billing (HMO, insurance, savings plans)', 'employee' => $col('benefit_deductions'), 'employer' => $col('employer_benefits'), 'ec' => 0],
            ], fn (array $r) => $r['agency'] !== 'Benefits' || $r['employee'] + $r['employer'] > 0)),
            'adjustmentCategories' => collect(PayrollAdjustment::CATEGORIES)->map(fn ($c, $key) => ['key' => $key, 'kind' => $c[0], 'label' => $c[1], 'taxable' => $c[2]])->values(),
            // Accounts the run's company holds or shares, with the holder shown in the options.
            'bankAccounts' => BankAccount::query()->withoutEntityScope()->with('entity:id,name')->usableBy($run->entity_id)->orderBy('name')
                ->get(['id', 'entity_id', 'name', 'bank_name', 'account_number', 'is_active'])
                ->map(fn (BankAccount $b) => [...$b->only(['id', 'name', 'bank_name', 'account_number', 'is_active']), 'company' => $b->entity?->name]),
        ]);
    }

    public function timesheetReview(PayrollPeriod $payrollPeriod): JsonResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollPeriod), 404);

        return response()->json($this->payrollService->timesheetReview($payrollPeriod));
    }

    public function closeMissingDays(PayrollPeriod $payrollPeriod): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollPeriod), 404);

        $summary = $this->payrollService->closeMissingDays($payrollPeriod);
        if ($summary['dates_closed'] === 0) {
            return redirect()->back()->with('status', 'No past unrecorded working days to close for this cut-off.');
        }

        $daysWord = str('day')->plural($summary['dates_closed']);

        return redirect()->back()->with(
            'status',
            "Closed {$summary['dates_closed']} past {$daysWord}: {$summary['absent']} absent, {$summary['on_leave']} on leave, {$summary['official_business']} official business, {$summary['holiday']} holiday."
        );
    }

    public function compute(Request $request, PayrollPeriod $payrollPeriod): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollPeriod), 404);

        $run = $this->payrollService->compute($payrollPeriod, $request->user());

        return redirect()->route('payroll.runs.show', $run)->with('status', "Payroll for {$payrollPeriod->code} computed for {$run->headcount} employees. Review it before approving.");
    }

    public function recompute(Request $request, PayrollRun $payrollRun): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        $this->payrollService->compute($payrollRun->period, $request->user());

        return redirect()->back()->with('status', 'Payroll recomputed with the latest time records, leave and adjustments.');
    }

    public function approve(Request $request, PayrollRun $payrollRun): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        $this->payrollService->approve($payrollRun, $request->user());

        return redirect()->back()->with('status', 'Payroll approved. Time records for this cut-off are now locked.');
    }

    public function reopen(PayrollRun $payrollRun): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        $this->payrollService->reopen($payrollRun);

        return redirect()->back()->with('status', 'Payroll returned to draft. Time records are unlocked for corrections.');
    }

    public function post(Request $request, PayrollRun $payrollRun): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        $run = $this->payrollService->post($payrollRun, $request->user());

        return redirect()->back()->with('status', 'Payroll posted to the general ledger'.($run->journalEntry ? " as {$run->journalEntry->entry_no}." : '.'));
    }

    public function pay(Request $request, PayrollRun $payrollRun): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        $data = $request->validate([
            'paid_on' => ['required', 'date'],
            // A bank account the run's company holds or shares, for employees without a payroll bank (cash or cheque).
            'bank_account_id' => ['nullable', 'integer'],
        ]);

        $fallback = isset($data['bank_account_id'])
            ? BankAccount::query()->withoutEntityScope()->usableBy($payrollRun->entity_id)->where('is_active', true)->find($data['bank_account_id'])
                ?? throw ValidationException::withMessages(['bank_account_id' => 'Choose an active bank account of this company.'])
            : null;
        $this->payrollService->pay($payrollRun, $request->user(), $data['paid_on'], $fallback);

        return redirect()->back()->with('status', 'Payroll released. Payslips are now visible to employees.');
    }

    public function void(PayrollRun $payrollRun): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        $this->payrollService->void($payrollRun);

        return redirect()->route('payroll.runs.index', ['year' => $payrollRun->period->start_date->year])->with('status', "Draft {$payrollRun->run_no} voided.");
    }

    public function storeAdjustment(Request $request, PayrollRun $payrollRun): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        if (! $payrollRun->isDraft()) {
            throw ValidationException::withMessages(['status' => 'Adjustments can only be added to a draft payroll.']);
        }

        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('payslips', 'employee_id')->where('payroll_run_id', $payrollRun->id)],
            'category' => ['required', Rule::in(array_keys(PayrollAdjustment::CATEGORIES))],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999'],
            'taxable' => ['nullable', 'boolean'],
        ], [
            'employee_id.exists' => 'Pick an employee included in this payroll.',
        ]);

        [$kind, $label, $taxableDefault] = PayrollAdjustment::CATEGORIES[$data['category']];

        $payrollRun->adjustments()->create([
            'entity_id' => $payrollRun->entity_id,
            'employee_id' => $data['employee_id'],
            'kind' => $kind,
            'category' => $data['category'],
            'description' => ($data['description'] ?? null) ?: $label,
            'amount' => $data['amount'],
            'taxable' => $kind === PayrollAdjustment::KIND_EARNING ? ($data['taxable'] ?? $taxableDefault) : false,
            'created_by' => $request->user()->id,
        ]);

        $this->payrollService->compute($payrollRun->period, $request->user());

        return redirect()->back()->with('status', "{$label} added and payroll recomputed.");
    }

    public function destroyAdjustment(Request $request, PayrollRun $payrollRun, PayrollAdjustment $adjustment): RedirectResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);

        if (! $payrollRun->isDraft() || $adjustment->payroll_run_id !== $payrollRun->id) {
            throw ValidationException::withMessages(['status' => 'Adjustments can only be removed from a draft payroll.']);
        }

        $adjustment->delete();
        $this->payrollService->compute($payrollRun->period, $request->user());

        return redirect()->back()->with('status', 'Adjustment removed and payroll recomputed.');
    }

    /**
     * Printable landscape Payroll Sheet grouped by department with subtotals, employee signature column,
     * and approver signatory block (matches actual company payroll sheet layout).
     */
    public function sheet(PayrollRun $payrollRun): View|RedirectResponse
    {
        if (! $this->belongsToCurrentEntity($payrollRun)) {
            return redirect()->route('payroll.runs.index');
        }

        $run = $payrollRun->load(['entity:id,name', 'period', 'approver:id,firstname,lastname']);
        $periodsPerMonth = $run->period->periodsPerMonth();
        $hoursPerDay = (int) config('people.timekeeping.regular_hours_per_day', 8);

        $payslips = $run->payslips()
            ->with('employee:id,employee_code,firstname,middlename,lastname,department,position,pay_type,basic_pay')
            ->get()
            ->sortBy(fn (Payslip $p) => ($p->employee?->department ?: 'ZZZ').'|'.($p->employee?->lastname ?? '').'|'.($p->employee?->firstname ?? ''))
            ->values();

        $numericKeys = [
            'monthly_basic', 'monthly_de_minimis', 'total_monthly', 'period_basic', 'daily_rate', 'hourly_rate',
            'period_de_minimis', 'allow_bonus', 'daily_allowance', 'ot_amount', 'total_salary',
            'absent', 'late', 'absent_late_deduction', 'tax', 'sss', 'mpf', 'phee', 'hdmf', 'loans', 'sss_loan', 'hdmf_loan', 'ext_loan',
            'total_deductions', 'adj_add', 'adj_less', 'net_pay',
        ];
        $sumRows = function (Collection $rows) use ($numericKeys): array {
            $out = [];
            foreach ($numericKeys as $k) {
                $out[$k] = round((float) $rows->sum($k), 2);
            }

            return $out;
        };

        $mapped = $payslips->map(function (Payslip $p) use ($periodsPerMonth) {
            $e = $p->employee;
            $meta = $p->meta ?? [];
            $rates = $meta['rates'] ?? [];
            $monthlyBasic = round((float) ($rates['monthly'] ?? ($e?->monthlyRate() ?? 0)), 2);
            $dailyRate = round((float) ($rates['daily'] ?? 0), 2);
            $hourlyRate = round((float) ($rates['hourly'] ?? 0), 2);

            $benefits = collect($meta['benefits'] ?? []);
            $adjustments = collect($meta['adjustments'] ?? []);

            // De minimis: non-taxable fixed earning benefits + de_minimis adjustments.
            $periodDeMinimis = round(
                (float) $benefits->filter(fn ($b) => ($b['mode'] ?? '') === 'earning' && ! ($b['taxable'] ?? false) && ! array_key_exists('days', $b))->sum('earning')
                + (float) $adjustments->where('kind', PayrollAdjustment::KIND_EARNING)->where('category', 'de_minimis')->sum('amount'),
                2
            );
            $monthlyDeMinimis = round($periodDeMinimis * $periodsPerMonth, 2);

            // Daily allowance: per-day earning benefits.
            $dailyAllowance = round(
                (float) $benefits->filter(fn ($b) => ($b['mode'] ?? '') === 'earning' && array_key_exists('days', $b))->sum('earning'),
                2
            );

            // Allowance / bonus / commission / reimbursement.
            $allowBonus = round(
                (float) $benefits->filter(fn ($b) => ($b['mode'] ?? '') === 'earning' && ($b['taxable'] ?? false) && ! array_key_exists('days', $b))->sum('earning')
                + (float) $adjustments->where('kind', PayrollAdjustment::KIND_EARNING)->whereIn('category', ['allowance', 'bonus', 'reimbursement'])->sum('amount'),
                2
            );

            // Adjustments Add (salary_adjustment) & Less (overpayment, other_deduction, benefit_deductions).
            $adjAdd = round((float) $adjustments->where('kind', PayrollAdjustment::KIND_EARNING)->where('category', 'salary_adjustment')->sum('amount'), 2);
            $adjLess = round(
                (float) $adjustments->where('kind', PayrollAdjustment::KIND_DEDUCTION)->whereIn('category', ['overpayment', 'other_deduction'])->sum('amount')
                + (float) $p->benefit_deductions,
                2
            );

            $loans = round((float) $adjustments->where('kind', PayrollAdjustment::KIND_DEDUCTION)->whereIn('category', ['cash_advance', 'company_loan'])->sum('amount'), 2);
            $sssLoan = round((float) $adjustments->where('kind', PayrollAdjustment::KIND_DEDUCTION)->where('category', 'sss_loan')->sum('amount'), 2);
            $hdmfLoan = round((float) $adjustments->where('kind', PayrollAdjustment::KIND_DEDUCTION)->where('category', 'pagibig_loan')->sum('amount'), 2);
            $extLoan = round((float) $adjustments->where('kind', PayrollAdjustment::KIND_DEDUCTION)->where('category', 'external_loan')->sum('amount'), 2);

            $periodBasic = round((float) $p->basic_pay, 2);
            $otAmount = round((float) $p->ot_pay + (float) $p->holiday_pay + (float) $p->night_diff_pay, 2);
            $totalSalary = round($periodBasic + $periodDeMinimis + $allowBonus + $dailyAllowance + $otAmount, 2);

            $absent = round((float) $p->absences + (float) $p->unpaid_leave, 2);
            $late = round((float) $p->tardiness, 2);
            $absentLateDeduction = 0.00;
            $tax = round((float) $p->withholding_tax, 2);
            $sss = round((float) $p->sss, 2);
            $mpf = round((float) $p->sss_mpf, 2);
            $phee = round((float) $p->philhealth, 2);
            $hdmf = round((float) $p->pagibig, 2);

            $totalDeductions = round($absent + $late + $absentLateDeduction + $tax + $sss + $mpf + $phee + $hdmf + $loans + $sssLoan + $hdmfLoan + $extLoan, 2);

            return [
                'department' => $e?->department ?: 'UNASSIGNED',
                'employee_code' => $e?->employee_code ?? '',
                'full_name' => $e ? trim("{$e->lastname}, {$e->firstname}") : '—',
                'monthly_basic' => $monthlyBasic,
                'monthly_de_minimis' => $monthlyDeMinimis,
                'total_monthly' => round($monthlyBasic + $monthlyDeMinimis, 2),
                'period_basic' => $periodBasic,
                'daily_rate' => $dailyRate,
                'hourly_rate' => $hourlyRate,
                'period_de_minimis' => $periodDeMinimis,
                'allow_bonus' => $allowBonus,
                'daily_allowance' => $dailyAllowance,
                'ot_amount' => $otAmount,
                'total_salary' => $totalSalary,
                'absent' => $absent,
                'late' => $late,
                'absent_late_deduction' => $absentLateDeduction,
                'tax' => $tax,
                'sss' => $sss,
                'mpf' => $mpf,
                'phee' => $phee,
                'hdmf' => $hdmf,
                'loans' => $loans,
                'sss_loan' => $sssLoan,
                'hdmf_loan' => $hdmfLoan,
                'ext_loan' => $extLoan,
                'total_deductions' => $totalDeductions,
                'adj_add' => $adjAdd,
                'adj_less' => $adjLess,
                'net_pay' => round((float) $p->net_pay, 2),
            ];
        });

        $groups = $mapped->groupBy('department')->map(fn (Collection $rows, string $dept) => [
            'department' => $dept,
            'rows' => $rows->values()->all(),
            'subtotal' => $sumRows($rows),
        ])->values()->all();

        $approver = $run->approver ? trim("{$run->approver->firstname} {$run->approver->lastname}") : '';

        return view('payroll.sheet', [
            'run' => $run,
            'entityName' => $run->entity?->name ?? config('app.name'),
            'periodLabel' => $run->period->start_date->format('m/d/Y').' - '.$run->period->end_date->format('m/d/Y'),
            'periodsPerMonth' => $periodsPerMonth,
            'hoursPerDay' => $hoursPerDay,
            'groups' => $groups,
            'grandTotal' => $sumRows($mapped),
            'approverName' => $approver,
            'printedAt' => now('Asia/Manila')->format('n/j/Y g:i:s A'),
        ]);
    }

    /**
     * CSV downloads: the payroll register, or the bank disbursement list for crediting payroll accounts.
     */
    public function export(PayrollRun $payrollRun, string $type): StreamedResponse
    {
        abort_unless($this->belongsToCurrentEntity($payrollRun), 404);
        abort_unless(in_array($type, ['register', 'bank'], true), 404);

        $payslips = $payrollRun->payslips()->with('employee')->get()->sortBy(fn (Payslip $p) => $p->employee?->lastname)->values();
        $filename = "{$payrollRun->run_no}-{$type}.csv";

        [$header, $rows] = $type === 'bank'
            ? $this->bankRows($payslips, $this->chargeBanks($payrollRun))
            : $this->registerRows($payslips);

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    // -----------------------------------------------------------------------------------------

    /**
     * @param  Collection<int, Payslip>  $payslips
     */
    private function registerRows(Collection $payslips): array
    {
        $header = [
            'Employee No.', 'Employee', 'Department', 'Position', 'Pay type', 'Days worked', 'Basic pay', 'Absences / not employed', 'Late & undertime', 'Unpaid leave',
            'Overtime', 'Holiday & rest-day pay', 'Night differential', 'Taxable allowances', 'Non-taxable allowances', 'Gross pay',
            'SSS (EE)', 'SSS MPF (EE)', 'PhilHealth (EE)', 'Pag-IBIG (EE)', 'Taxable income', 'Withholding tax', 'Other deductions', 'Net pay',
            'SSS (ER)', 'SSS MPF (ER)', 'SSS EC', 'PhilHealth (ER)', 'Pag-IBIG (ER)', '13th month accrual', 'MWE',
        ];

        $rows = $payslips->map(fn (Payslip $p) => [
            $p->employee?->employee_code, $p->employee?->name, $p->employee?->department, $p->employee?->position, $p->employee?->pay_type, $p->meta['days']['worked'] ?? '',
            $p->basic_pay, $p->absences, $p->tardiness, $p->unpaid_leave, $p->ot_pay, $p->holiday_pay, $p->night_diff_pay,
            $p->taxable_allowances, $p->non_taxable_allowances, $p->gross_pay, $p->sss, $p->sss_mpf, $p->philhealth, $p->pagibig,
            $p->taxable_income, $p->withholding_tax, $p->other_deductions, $p->net_pay,
            $p->sss_er, $p->sss_mpf_er, $p->sss_ec, $p->philhealth_er, $p->pagibig_er, $p->thirteenth_month_accrual, $p->is_mwe ? 'Yes' : 'No',
        ])->all();

        return [$header, $rows];
    }

    /**
     * Grouped by the company bank charged, so each bank's list can be uploaded on its own.
     *
     * @param  Collection<int, Payslip>  $payslips
     * @param  Collection<int, BankAccount|null>  $charges
     */
    private function bankRows(Collection $payslips, Collection $charges): array
    {
        $paidFrom = fn (Payslip $p) => $charges[$p->id]?->name ?? 'Not set';

        $rows = $payslips
            ->filter(fn (Payslip $p) => (float) $p->net_pay > 0)
            ->sortBy(fn (Payslip $p) => $paidFrom($p).' '.$p->employee?->lastname)
            ->map(fn (Payslip $p) => [
                $p->employee?->employee_code,
                $p->employee?->name,
                $p->employee?->bank_name ?: 'CASH / CHEQUE',
                $p->employee?->bank_account_no ?: '',
                number_format((float) $p->net_pay, 2, '.', ''),
                $paidFrom($p),
            ])->values()->all();

        return [['Employee No.', 'Account name', 'Bank', 'Account number', 'Net pay', 'Paid from'], $rows];
    }

    private function belongsToCurrentEntity(PayrollRun|PayrollPeriod $model): bool
    {
        $entityId = app(EntityContext::class)->id();

        return $entityId === null || (int) $model->entity_id === (int) $entityId;
    }

    /**
     * The company bank each payslip is charged to: the employee's preset until the run is paid, then the bank it was
     * paid from (the run's bank for runs paid before payslips kept their own).
     *
     * @return Collection<int, BankAccount|null> keyed by payslip id
     */
    private function chargeBanks(PayrollRun $run): Collection
    {
        if ($run->status !== PayrollRun::STATUS_PAID) {
            return $this->payrollService->chargeBanks($run);
        }

        $banks = BankAccount::query()->withoutEntityScope()->usableBy($run->entity_id)->get()->keyBy('id');

        return $run->payslips()->get(['id', 'charge_bank_account_id'])
            ->mapWithKeys(fn (Payslip $p) => [$p->id => $banks->get($p->charge_bank_account_id ?? $run->bank_account_id)]);
    }
}
