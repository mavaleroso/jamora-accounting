<?php

namespace App\Services\Payroll;

use App\Exceptions\AccountingException;
use App\Models\Account;
use App\Models\AccountType;
use App\Models\AttendanceRequest;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BenefitProgram;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\EmployeeBenefit;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\PayrollAdjustment;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Accounting\JournalPostingService;
use App\Services\People\AttendanceCalculator;
use App\Support\ChartOfAccounts;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payroll run lifecycle:
 *
 *   compute  -> draft     payslips computed from approved time records, leave and adjustments; recomputable
 *   approve  -> approved  cut-off time records are locked so the numbers cannot drift
 *   reopen   -> draft     (approved only) unlocks the time records for corrections
 *   post     -> posted    journal entry: salaries + employer contributions vs. statutory payables and net pay
 *   pay      -> paid      payment entry: salaries payable vs. each employee's registered payroll bank; payslips become final
 *   void     -> void      (draft only) discards the run so the period can be computed again
 */
class PayrollService
{
    public function __construct(
        protected JournalPostingService $journalPostingService,
        protected PayrollCalculator $calculator,
        protected AttendanceCalculator $attendance
    ) {}

    /**
     * Compute the period's draft run, creating it if the period has none.
     */
    public function compute(PayrollPeriod $period, User|int $user): PayrollRun
    {
        $userId = $user instanceof User ? $user->id : $user;
        $run = $period->activeRun()->first();

        if ($run && ! $run->isDraft()) {
            throw ValidationException::withMessages([
                'payroll_period_id' => "Payroll for {$period->code} is already {$run->status}. Return it to draft before recomputing.",
            ]);
        }

        return DB::transaction(function () use ($period, $run, $userId) {
            $run ??= PayrollRun::query()->create([
                'entity_id' => $period->entity_id,
                'payroll_period_id' => $period->id,
                'run_no' => $this->nextRunNo($period),
                'status' => PayrollRun::STATUS_DRAFT,
            ]);

            $this->computeInto($run, $period, $userId);
            $period->update(['status' => 'processing']);

            return $run->fresh(['payslips.employee']);
        });
    }

    public function approve(PayrollRun $run, User $user): PayrollRun
    {
        $this->assertStatus($run, PayrollRun::STATUS_DRAFT, 'approved');

        $negative = $run->payslips()->where('net_pay', '<', 0)->count();
        if ($negative > 0) {
            throw ValidationException::withMessages([
                'status' => "{$negative} payslip(s) have negative net pay. Reduce their deductions before approving.",
            ]);
        }
        if ($run->payslips()->count() === 0) {
            throw ValidationException::withMessages(['status' => 'There are no payslips to approve.']);
        }

        // Every working day of the cut-off must be recorded, complete and approved in Time & Attendance.
        $blockers = collect($this->timekeepingBlockers($run))->filter(fn ($b) => $b['count'] > 0);
        if ($blockers->isNotEmpty()) {
            throw ValidationException::withMessages([
                'status' => $blockers->map(fn ($b) => "{$b['count']} {$b['message']}")->implode(' '),
            ]);
        }

        return DB::transaction(function () use ($run, $user) {
            $period = $run->period;

            // Lock the cut-off so time records cannot change under an approved payroll.
            DtrEntry::query()
                ->withoutEntityScope()
                ->whereIn('employee_id', $run->payslips()->pluck('employee_id'))
                ->whereBetween('work_date', [$period->start_date->toDateString(), $period->end_date->toDateString()])
                ->where('status', '!=', DtrEntry::STATUS_REJECTED)
                ->update(['status' => DtrEntry::STATUS_LOCKED, 'payroll_period_id' => $period->id]);

            $run->update([
                'status' => PayrollRun::STATUS_APPROVED,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            return $run->fresh();
        });
    }

    /**
     * Send an approved run back to draft and unlock its time records for corrections.
     */
    public function reopen(PayrollRun $run): PayrollRun
    {
        $this->assertStatus($run, PayrollRun::STATUS_APPROVED, 'returned to draft');

        return DB::transaction(function () use ($run) {
            $this->unlockTimeRecords($run);
            $run->update(['status' => PayrollRun::STATUS_DRAFT, 'approved_by' => null, 'approved_at' => null]);

            return $run->fresh();
        });
    }

    /**
     * Book the payroll in the general ledger.
     *
     *   Dr Salaries and Wages                     gross pay
     *   Dr Employer Statutory Contributions       SSS ER + EC, PhilHealth ER, Pag-IBIG ER
     *   Dr Employee Benefits Expense              employer share of benefit programs (HMO, insurance...)
     *      Cr SSS / PhilHealth / Pag-IBIG Payable  employee + employer shares
     *      Cr Withholding Tax Payable              tax withheld
     *      Cr Other Payroll Deductions Payable     loans, cash advances...
     *      Cr Employee Benefits Payable            benefit programs, employee + employer shares
     *      Cr Salaries Payable                     net pay
     */
    public function post(PayrollRun $run, User|int $user): PayrollRun
    {
        $user = $user instanceof User ? $user : User::findOrFail($user);
        $this->assertStatus($run, PayrollRun::STATUS_APPROVED, 'posted');

        return DB::transaction(function () use ($run, $user) {
            $p = $run->payslips;
            $sum = fn (string $col) => round((float) $p->sum($col), 2);

            // Split manual deduction adjustments into their proper GL accounts:
            // company loans / cash advances reduce Advances to Employees (Asset);
            // SSS and Pag-IBIG loans credit their agency payables; everything else goes to Other Deductions Payable.
            $deductionAdjustments = $run->adjustments()
                ->where('kind', PayrollAdjustment::KIND_DEDUCTION)
                ->get(['category', 'amount']);
            $advances = round((float) $deductionAdjustments->whereIn('category', ['cash_advance', 'company_loan'])->sum('amount'), 2);
            $sssLoans = round((float) $deductionAdjustments->where('category', 'sss_loan')->sum('amount'), 2);
            $pagibigLoans = round((float) $deductionAdjustments->where('category', 'pagibig_loan')->sum('amount'), 2);
            $totalAdjDeductions = round($sum('other_deductions') - $sum('benefit_deductions'), 2);
            $otherAdj = round($totalAdjDeductions - $advances - $sssLoans - $pagibigLoans, 2);

            $lines = array_values(array_filter([
                $this->line('salaries_expense', $sum('gross_pay'), 0, 'Gross pay'),
                $this->line('employer_contributions', $sum('sss_er') + $sum('sss_mpf_er') + $sum('sss_ec') + $sum('philhealth_er') + $sum('pagibig_er'), 0, 'Employer share — SSS, MPF, EC, PhilHealth, Pag-IBIG'),
                $this->line('benefits_expense', $sum('employer_benefits'), 0, 'Employer share — benefit programs'),
                $this->line('sss_payable', 0, $sum('sss') + $sum('sss_mpf') + $sum('sss_er') + $sum('sss_mpf_er') + $sum('sss_ec'), 'SSS contributions (EE + MPF + ER + EC)'),
                $this->line('philhealth_payable', 0, $sum('philhealth') + $sum('philhealth_er'), 'PhilHealth premiums (EE + ER)'),
                $this->line('pagibig_payable', 0, $sum('pagibig') + $sum('pagibig_er'), 'Pag-IBIG contributions (EE + ER)'),
                $this->line('withholding_tax_payable', 0, $sum('withholding_tax'), 'Withholding tax on compensation'),
                $this->line('employee_advances', 0, $advances, 'Employee cash advances and company loans recovered'),
                $this->line('sss_loans_payable', 0, $sssLoans, 'SSS salary / calamity loan amortizations'),
                $this->line('pagibig_loans_payable', 0, $pagibigLoans, 'Pag-IBIG loan amortizations'),
                $this->line('other_deductions_payable', 0, $otherAdj, 'External loans and other payroll deductions'),
                $this->line('benefits_payable', 0, $sum('benefit_deductions') + $sum('employer_benefits'), 'Benefit programs (EE + ER)'),
                $this->line('salaries_payable', 0, $sum('net_pay'), 'Net pay'),
            ]));

            $entry = $this->journalEntry([
                'journal_id' => $this->journal()->id,
                // Accrued in the cut-off it covers: the 16th–end cut-off is paid next month, but its cost is this month's.
                'entry_date' => $run->period->end_date->toDateString(),
                'reference' => $run->run_no,
                'memo' => "Payroll {$run->period->code} ({$run->period->start_date->format('M j')}–{$run->period->end_date->format('M j, Y')})",
                'source_system' => 'payroll',
                'source_type' => 'payroll_run',
                'source_id' => $run->id,
            ], $lines, $user);

            $run->update([
                'status' => PayrollRun::STATUS_POSTED,
                'journal_entry_id' => $entry->id,
                'posted_by' => $user->id,
                'posted_at' => now(),
            ]);
            $run->period->update(['status' => 'posted']);

            return $run->fresh();
        });
    }

    /**
     * The registered bank account each payslip's net pay is charged to: the employee's payroll bank when it is an
     * active account the run's company holds or shares, else $fallback (null when none is given).
     *
     * @return Collection<int, BankAccount|null> keyed by payslip id
     */
    public function chargeBanks(PayrollRun $run, ?BankAccount $fallback = null): Collection
    {
        $banks = BankAccount::query()->withoutEntityScope()->usableBy($run->entity_id)->where('is_active', true)->get()->keyBy('id');

        return $run->payslips()->with('employee:id,charge_bank_account_id')->get()
            ->mapWithKeys(fn (Payslip $p) => [$p->id => $banks->get($p->employee?->charge_bank_account_id) ?? $fallback]);
    }

    /**
     * Record the release of net pay: Dr Salaries Payable / Cr each registered bank account charged. Every employee is
     * paid from their payroll bank; those without one (cash or cheque) from $fallback, which must then be given.
     * Each payslip keeps the bank it was paid from.
     */
    public function pay(PayrollRun $run, User $user, string $paidOn, ?BankAccount $fallback = null): PayrollRun
    {
        $this->assertStatus($run, PayrollRun::STATUS_POSTED, 'released');

        $charges = $this->chargeBanks($run, $fallback);
        $unpaid = $charges->filter(fn (?BankAccount $bank) => $bank === null)->count();
        if ($unpaid > 0) {
            throw ValidationException::withMessages(['bank_account_id' => "Choose the registered bank account to pay the {$unpaid} "
                .str('employee')->plural($unpaid).' without a payroll bank from.']);
        }

        return DB::transaction(function () use ($run, $user, $paidOn, $charges) {
            $payslips = $run->payslips()->get();
            $net = round((float) $payslips->sum('net_pay'), 2);
            $banks = $charges->filter()->unique('id')->values();

            $credits = $payslips->groupBy(fn (Payslip $p) => $charges[$p->id]->id)
                ->map(function (Collection $slips) use ($charges, $run) {
                    $bank = $charges[$slips->first()->id];
                    $amount = round((float) $slips->sum('net_pay'), 2);
                    $people = $slips->count().' '.str('employee')->plural($slips->count());

                    return $amount == 0 ? null : [
                        // The run's company's own Cash in Bank sub-account for the bank (1011, 1012, …).
                        'account_id' => ChartOfAccounts::ensureBankLedger($bank, (int) $run->entity_id)->id,
                        'debit' => 0,
                        'credit' => $amount,
                        'memo' => "Payroll disbursement — {$bank->name} ({$people})",
                        'bank' => $bank,
                        'people' => $people,
                    ];
                })
                ->filter()
                ->values()
                ->all();

            $entry = $this->journalEntry([
                'journal_id' => $this->journal()->id,
                'entry_date' => $paidOn,
                'reference' => $run->run_no.'-PAY',
                'memo' => "Release of payroll {$run->period->code} via ".$banks->pluck('name')->join(', '),
                'source_system' => 'payroll',
                'source_type' => 'payroll_payment',
                'source_id' => $run->id,
            ], array_values(array_filter([
                $this->line('salaries_payable', $net, 0, 'Net pay released'),
                ...array_map(fn (array $credit) => Arr::except($credit, ['bank', 'people']), $credits),
            ])), $user);

            // Each bank's register shows the release, tagged with the run's company, so it can be reconciled.
            foreach ($credits as $credit) {
                BankTransaction::query()->create([
                    'bank_account_id' => $credit['bank']->id,
                    'entity_id' => $run->entity_id,
                    'txn_date' => $paidOn,
                    'description' => "Payroll release {$run->period->code} ({$credit['people']})",
                    'amount' => $credit['credit'],
                    'direction' => 'out',
                    'reference' => $run->run_no.'-PAY',
                    'source_type' => 'payroll_payment',
                    'source_id' => $run->id,
                    'journal_entry_id' => $entry->id,
                    'is_cleared' => false,
                ]);
            }

            foreach ($payslips as $payslip) {
                $payslip->update(['charge_bank_account_id' => $charges[$payslip->id]->id]);
            }

            $run->update([
                'status' => PayrollRun::STATUS_PAID,
                'paid_by' => $user->id,
                'paid_at' => now(),
                'paid_on' => $paidOn,
                // The run's bank when everyone was paid from one account; each payslip keeps its own.
                'bank_account_id' => $banks->count() === 1 ? $banks->first()->id : null,
                'payment_journal_entry_id' => $entry->id,
            ]);
            $run->period->update(['status' => 'paid']);

            return $run->fresh();
        });
    }

    public function void(PayrollRun $run): PayrollRun
    {
        $this->assertStatus($run, PayrollRun::STATUS_DRAFT, 'voided');

        $run->update(['status' => PayrollRun::STATUS_VOID, 'voided_at' => now()]);
        $run->period->update(['status' => 'open']);

        return $run;
    }

    /**
     * Time & Attendance issues that block approval: the cut-off is paid only from recorded, complete,
     * approved days, on payslips computed after the last change to those days.
     *
     * @return array<string, array{count: int, message: string}>
     */
    public function timekeepingBlockers(PayrollRun $run): array
    {
        $period = $run->period;
        $range = [$period->start_date->toDateString(), $period->end_date->toDateString()];
        // Timekeeping-exempt employees (e.g. owners / executives) do not punch DTR and must not block approval.
        $trackedEmployeeIds = $run->payslips()
            ->whereHas('employee', fn ($q) => $q->withoutEntityScope()->where('is_timekeeping_exempt', false))
            ->pluck('employee_id');
        $records = fn () => DtrEntry::query()->withoutEntityScope()->whereIn('employee_id', $trackedEmployeeIds)->whereBetween('work_date', $range);
        $computedAt = $run->payslips()->min('created_at');

        return [
            'open_records' => [
                'count' => $records()->where('status', DtrEntry::STATUS_OPEN)->count(),
                'message' => 'time records in this cut-off are not yet approved — approve or decline them in Time & Attendance.',
            ],
            'incomplete' => [
                'count' => $records()->where('attendance_status', 'incomplete')->where('status', '!=', DtrEntry::STATUS_REJECTED)->count(),
                'message' => 'time records have a missing punch — fix the times or decline the day in Time & Attendance.',
            ],
            'no_record_days' => [
                'count' => $run->payslips()->whereIn('employee_id', $trackedEmployeeIds)->get(['meta'])->filter(fn (Payslip $p) => ($p->meta['days']['no_record'] ?? 0) > 0)->count(),
                'message' => 'employees have working days without a time record — close those days in Time & Attendance, then recompute.',
            ],
            'changed_since_compute' => [
                'count' => $computedAt ? $records()->where('updated_at', '>', $computedAt)->count() : 0,
                'message' => 'time records changed after this payroll was computed — recompute so the payslips use them.',
            ],
        ];
    }

    /**
     * Run-level checks shown before approval. Each item: [level, message, count].
     *
     * @return array<int, array{level: string, message: string, count: int, key: string}>
     */
    public function preflight(PayrollRun $run): array
    {
        $period = $run->period;
        $range = [$period->start_date->toDateString(), $period->end_date->toDateString()];
        $employeeIds = $run->payslips()->pluck('employee_id');
        $items = [];
        $add = function (string $key, string $level, int $count, string $message) use (&$items) {
            if ($count > 0) {
                $items[] = compact('key', 'level', 'count', 'message');
            }
        };

        foreach ($this->timekeepingBlockers($run) as $key => $blocker) {
            $add($key, 'error', $blocker['count'], $blocker['message']);
        }

        $add('pending_requests', 'warning',
            AttendanceRequest::query()->withoutEntityScope()->whereIn('employee_id', $employeeIds)->where('status', 'pending')->whereBetween('work_date', $range)->count()
            + LeaveRequest::query()->withoutEntityScope()->whereIn('employee_id', $employeeIds)->where('status', LeaveRequest::STATUS_PENDING)
                ->whereDate('start_date', '<=', $range[1])->whereDate('end_date', '>=', $range[0])->count(),
            'requests (leave, overtime, corrections…) in this cut-off are still pending — decide them, then recompute.');

        $add('benefit_review', 'warning', EmployeeBenefit::query()->whereIn('employee_id', $employeeIds)->whereNotNull('review_flagged_at')->distinct()->count('employee_id'),
            'employees have benefit shares to review after a salary change — update them in Benefits Administration, then recompute.');

        $payslips = $run->payslips()->with('employee:id,bank_name,bank_account_no')->get();
        $add('negative_net', 'error', $payslips->where('net_pay', '<', 0)->count(), 'payslips have negative net pay — approval is blocked.');
        $add('no_bank', 'info', $payslips->filter(fn (Payslip $p) => blank($p->employee?->bank_account_no))->count(),
            'employees have no payroll bank account and must be paid by cash or cheque.');
        $add('missing_ids', 'info', $payslips->filter(fn (Payslip $p) => collect($p->meta['warnings'] ?? [])->contains(fn ($w) => str_contains($w, 'number on file')))->count(),
            'employees are missing an SSS, PhilHealth, Pag-IBIG or TIN number needed for remittance.');

        return $items;
    }

    /**
     * Per-employee timesheet readiness breakdown for a pay period, shown in the pre-compute review modal
     * so unapproved days, missing punches, unrecorded working days, and pending requests can be inspected
     * and resolved before generating payroll.
     *
     * @return array<string, mixed>
     */
    public function timesheetReview(PayrollPeriod $period): array
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();
        $today = Carbon::today();
        $todayStr = $today->toDateString();

        $employees = $this->eligibleEmployees($period);
        $employeeIds = $employees->pluck('id');

        $dtrsByEmployee = DtrEntry::query()
            ->withoutEntityScope()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('work_date', [$start, $end])
            ->orderBy('work_date')
            ->get()
            ->groupBy('employee_id');

        $pendingAttendanceRequests = AttendanceRequest::query()
            ->withoutEntityScope()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'pending')
            ->whereBetween('work_date', [$start, $end])
            ->orderBy('work_date')
            ->get();

        $pendingCorrectionsByKey = $pendingAttendanceRequests
            ->where('request_type', AttendanceRequest::TYPE_CORRECTION)
            ->keyBy(fn (AttendanceRequest $r) => $r->employee_id.'|'.$r->work_date->toDateString());

        $pendingAttByEmployee = $pendingAttendanceRequests->groupBy('employee_id');

        $pendingLeavesByEmployee = LeaveRequest::query()
            ->withoutEntityScope()
            ->with('type:id,code,name')
            ->whereIn('employee_id', $employeeIds)
            ->where('status', LeaveRequest::STATUS_PENDING)
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->orderBy('start_date')
            ->get()
            ->groupBy('employee_id');

        $holidayCache = [];
        $isHoliday = function (int $entityId, Carbon $date) use (&$holidayCache): bool {
            $key = $entityId.'|'.$date->toDateString();

            return $holidayCache[$key] ??= (bool) $this->attendance->holidayFor($entityId, $date);
        };

        $summary = [
            'employees' => $employees->count(),
            'ready_employees' => 0,
            'employees_with_issues' => 0,
            'approved' => 0,
            'locked' => 0,
            'open' => 0,
            'ready_to_approve' => 0,
            'incomplete' => 0,
            'rejected' => 0,
            'missing_days' => 0,
            'past_missing_days' => 0,
            'pending_corrections' => 0,
            'pending_requests' => 0,
            'total_regular_hours' => 0.0,
            'total_ot_hours' => 0.0,
        ];

        $pastMissingDates = [];
        $employeeRows = [];

        foreach ($employees as $employee) {
            $from = $period->start_date->copy();
            $to = $period->end_date->copy();
            if ($employee->hire_date && $employee->hire_date->gt($from)) {
                $from = $employee->hire_date->copy()->startOfDay();
            }
            if ($employee->separation_date && $employee->separation_date->lt($to)) {
                $to = $employee->separation_date->copy()->startOfDay();
            }

            $empDtrs = $dtrsByEmployee->get($employee->id, collect())
                ->keyBy(fn (DtrEntry $d) => Carbon::parse($d->work_date)->toDateString());

            $counts = [
                'scheduled_days' => 0,
                'recorded_days' => 0,
                'approved' => 0,
                'locked' => 0,
                'open' => 0,
                'ready_to_approve' => 0,
                'incomplete' => 0,
                'rejected' => 0,
                'missing_days' => 0,
                'past_missing_days' => 0,
                'pending_corrections' => 0,
                'regular_hours' => 0.0,
                'ot_hours' => 0.0,
                'tardiness_minutes' => 0,
                'undertime_minutes' => 0,
            ];

            $days = [];

            foreach (CarbonPeriod::create($period->start_date, $period->end_date) as $date) {
                $dateStr = $date->toDateString();
                $dtr = $empDtrs->get($dateStr);

                if ($date->lt($from) || $date->gt($to)) {
                    continue;
                }

                $schedule = $dtr?->day_type
                    ? null
                    : $this->attendance->scheduleFor($employee, $date);
                $isRestDay = $dtr?->day_type
                    ? str_contains($dtr->day_type, 'rest_day')
                    : (bool) $schedule?->isRestDay;

                $holiday = $isHoliday((int) $employee->entity_id, $date);

                if (! $dtr) {
                    if (! $employee->is_timekeeping_exempt && ! $isRestDay && ! $holiday) {
                        $counts['scheduled_days']++;
                        $counts['missing_days']++;
                        $isPast = $date->lt($today);
                        if ($isPast) {
                            $counts['past_missing_days']++;
                            $pastMissingDates[$dateStr] = true;
                        }

                        $days[] = [
                            'date' => $dateStr,
                            'is_missing' => true,
                            'is_past' => $isPast,
                            'is_today_or_past' => $date->lte($today),
                            'dtr_id' => null,
                            'time_in' => null,
                            'break_out' => null,
                            'break_in' => null,
                            'time_out' => null,
                            'scheduled_in' => $schedule?->start ? substr($schedule->start, 0, 5) : null,
                            'scheduled_out' => $schedule?->end ? substr($schedule->end, 0, 5) : null,
                            'regular_hours' => 0.0,
                            'ot_hours_approved' => 0.0,
                            'tardiness_minutes' => 0,
                            'undertime_minutes' => 0,
                            'day_type' => 'regular',
                            'attendance_status' => 'missing',
                            'status' => null,
                            'notes' => null,
                            'pending_correction' => null,
                        ];
                    }

                    continue;
                }

                if (! $isRestDay && ! $holiday) {
                    $counts['scheduled_days']++;
                }

                $correction = $pendingCorrectionsByKey->get($employee->id.'|'.$dateStr);
                if ($correction) {
                    $counts['pending_corrections']++;
                }

                if ($dtr->status === DtrEntry::STATUS_APPROVED) {
                    $counts['approved']++;
                } elseif ($dtr->status === DtrEntry::STATUS_LOCKED) {
                    $counts['locked']++;
                } elseif ($dtr->status === DtrEntry::STATUS_REJECTED) {
                    $counts['rejected']++;
                } else {
                    $counts['open']++;
                    if ($dtr->attendance_status !== 'incomplete' && ! $correction) {
                        $counts['ready_to_approve']++;
                    }
                }

                if ($dtr->status !== DtrEntry::STATUS_REJECTED) {
                    $counts['recorded_days']++;
                    if ($dtr->attendance_status === 'incomplete') {
                        $counts['incomplete']++;
                    }
                    $counts['regular_hours'] += (float) $dtr->regular_hours;
                    $counts['ot_hours'] += (float) $dtr->ot_hours_approved;
                    $counts['tardiness_minutes'] += (int) round((float) $dtr->tardiness_minutes);
                    $counts['undertime_minutes'] += (int) round((float) $dtr->undertime_minutes);
                }

                $days[] = [
                    'date' => $dateStr,
                    'is_missing' => false,
                    'is_past' => $date->lt($today),
                    'is_today_or_past' => $date->lte($today),
                    'dtr_id' => $dtr->id,
                    'time_in' => $dtr->time_in ? substr((string) $dtr->time_in, 0, 5) : null,
                    'break_out' => $dtr->break_out ? substr((string) $dtr->break_out, 0, 5) : null,
                    'break_in' => $dtr->break_in ? substr((string) $dtr->break_in, 0, 5) : null,
                    'time_out' => $dtr->time_out ? substr((string) $dtr->time_out, 0, 5) : null,
                    'scheduled_in' => $dtr->scheduled_in ? substr((string) $dtr->scheduled_in, 0, 5) : null,
                    'scheduled_out' => $dtr->scheduled_out ? substr((string) $dtr->scheduled_out, 0, 5) : null,
                    'regular_hours' => round((float) $dtr->regular_hours, 2),
                    'ot_hours_approved' => round((float) $dtr->ot_hours_approved, 2),
                    'tardiness_minutes' => (int) round((float) $dtr->tardiness_minutes),
                    'undertime_minutes' => (int) round((float) $dtr->undertime_minutes),
                    'day_type' => $dtr->day_type ?: 'regular',
                    'attendance_status' => $dtr->attendance_status,
                    'status' => $dtr->status,
                    'notes' => $dtr->notes,
                    'pending_correction' => $correction ? [
                        'id' => $correction->id,
                        'requested_time_in' => $correction->requested_time_in ? substr((string) $correction->requested_time_in, 0, 5) : null,
                        'requested_break_out' => $correction->requested_break_out ? substr((string) $correction->requested_break_out, 0, 5) : null,
                        'requested_break_in' => $correction->requested_break_in ? substr((string) $correction->requested_break_in, 0, 5) : null,
                        'requested_time_out' => $correction->requested_time_out ? substr((string) $correction->requested_time_out, 0, 5) : null,
                        'reason' => $correction->reason,
                    ] : null,
                ];
            }

            $empPendingAtt = $pendingAttByEmployee->get($employee->id, collect());
            $empPendingLeaves = $pendingLeavesByEmployee->get($employee->id, collect());
            $pendingItems = [
                ...$empPendingAtt->map(fn (AttendanceRequest $r) => [
                    'kind' => 'attendance',
                    'id' => $r->id,
                    'type' => $r->request_type,
                    'date_label' => $r->work_date->toDateString(),
                    'reason' => $r->reason,
                ])->all(),
                ...$empPendingLeaves->map(fn (LeaveRequest $l) => [
                    'kind' => 'leave',
                    'id' => $l->id,
                    'type' => $l->type?->name ?? 'Leave',
                    'date_label' => $l->start_date->toDateString() === $l->end_date->toDateString()
                        ? $l->start_date->toDateString()
                        : $l->start_date->toDateString().' – '.$l->end_date->toDateString(),
                    'reason' => $l->reason,
                ])->all(),
            ];

            $pendingCount = count($pendingItems);
            $blockingCount = $counts['open'] + $counts['incomplete'] + $counts['missing_days'];
            $status = $blockingCount > 0
                ? 'needs_attention'
                : ($pendingCount > 0 ? 'warning' : 'ready');

            if ($status === 'needs_attention') {
                $summary['employees_with_issues']++;
            } else {
                $summary['ready_employees']++;
            }

            $summary['approved'] += $counts['approved'];
            $summary['locked'] += $counts['locked'];
            $summary['open'] += $counts['open'];
            $summary['ready_to_approve'] += $counts['ready_to_approve'];
            $summary['incomplete'] += $counts['incomplete'];
            $summary['rejected'] += $counts['rejected'];
            $summary['missing_days'] += $counts['missing_days'];
            $summary['past_missing_days'] += $counts['past_missing_days'];
            $summary['pending_corrections'] += $counts['pending_corrections'];
            $summary['pending_requests'] += $pendingCount;
            $summary['total_regular_hours'] += $counts['regular_hours'];
            $summary['total_ot_hours'] += $counts['ot_hours'];

            $employeeRows[] = [
                'employee' => [
                    'id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'name' => $employee->name,
                    'position' => $employee->position,
                    'avatar_url' => $employee->avatar_url,
                    'pay_type' => $employee->pay_type ?: 'monthly',
                ],
                'status' => $status,
                'blocking_issues' => $blockingCount,
                'pending_requests' => $pendingCount,
                'scheduled_days' => $counts['scheduled_days'],
                'recorded_days' => $counts['recorded_days'],
                'approved' => $counts['approved'],
                'locked' => $counts['locked'],
                'open' => $counts['open'],
                'ready_to_approve' => $counts['ready_to_approve'],
                'incomplete' => $counts['incomplete'],
                'rejected' => $counts['rejected'],
                'missing_days' => $counts['missing_days'],
                'past_missing_days' => $counts['past_missing_days'],
                'pending_corrections' => $counts['pending_corrections'],
                'regular_hours' => round($counts['regular_hours'], 2),
                'ot_hours' => round($counts['ot_hours'], 2),
                'tardiness_minutes' => $counts['tardiness_minutes'],
                'undertime_minutes' => $counts['undertime_minutes'],
                'days' => $days,
                'pending_items' => $pendingItems,
            ];
        }

        // Put employees needing attention first so reviewers immediately see what needs resolving.
        usort($employeeRows, function (array $a, array $b) {
            $rank = ['needs_attention' => 0, 'warning' => 1, 'ready' => 2];
            $cmp = ($rank[$a['status']] ?? 2) <=> ($rank[$b['status']] ?? 2);

            return $cmp !== 0 ? $cmp : strcmp($a['employee']['name'], $b['employee']['name']);
        });

        ksort($pastMissingDates);
        $summary['total_regular_hours'] = round($summary['total_regular_hours'], 2);
        $summary['total_ot_hours'] = round($summary['total_ot_hours'], 2);
        $summary['is_ready'] = ($summary['open'] + $summary['incomplete'] + $summary['missing_days']) === 0;

        $activeRun = $period->activeRun()->first();

        return [
            'period' => [
                'id' => $period->id,
                'code' => $period->code,
                'start_date' => $start,
                'end_date' => $end,
                'pay_date' => $period->pay_date?->toDateString(),
                'cutoff_open' => $end >= $todayStr,
                'has_draft' => (bool) $activeRun?->isDraft(),
                'run_id' => $activeRun?->id,
            ],
            'summary' => $summary,
            'employees' => $employeeRows,
            'past_missing_dates' => array_keys($pastMissingDates),
            'today' => $todayStr,
        ];
    }

    /**
     * Close all past working days inside a pay period that have missing time records for the period's company.
     *
     * @return array{dates_closed: int, absent: int, on_leave: int, official_business: int, holiday: int, skipped: int}
     */
    public function closeMissingDays(PayrollPeriod $period): array
    {
        $review = $this->timesheetReview($period);
        $dates = $review['past_missing_dates'];

        $summary = ['dates_closed' => 0, 'absent' => 0, 'on_leave' => 0, 'official_business' => 0, 'holiday' => 0, 'skipped' => 0];
        foreach ($dates as $date) {
            foreach ($this->attendance->closeDay((int) $period->entity_id, $date) as $k => $v) {
                $summary[$k] = ($summary[$k] ?? 0) + $v;
            }
            $summary['dates_closed']++;
        }

        return $summary;
    }

    // -----------------------------------------------------------------------------------------

    /**
     * Everyone employed at any point of the cut-off and set to be paid.
     *
     * @return Collection<int, Employee>
     */
    protected function eligibleEmployees(PayrollPeriod $period): Collection
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        return Employee::query()
            ->withoutEntityScope()
            ->where('entity_id', $period->entity_id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $end))
            ->where(fn ($q) => $q->whereNull('separation_date')->orWhereDate('separation_date', '>=', $start))
            ->whereIn('employment_status', ['active', 'separated'])
            ->orderBy('lastname')
            ->orderBy('firstname')
            ->get();
    }

    protected function computeInto(PayrollRun $run, PayrollPeriod $period, int $userId): void
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $run->payslips()->delete();

        $employees = $this->eligibleEmployees($period);

        $dtrs = DtrEntry::query()
            ->withoutEntityScope()
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereBetween('work_date', [$start, $end])
            ->get()
            ->groupBy('employee_id');

        $leaves = LeaveRequest::query()
            ->withoutEntityScope()
            ->with('type:id,code,name,is_paid')
            ->whereIn('id', $dtrs->flatten()->pluck('leave_request_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        $adjustments = PayrollAdjustment::query()->where('payroll_run_id', $run->id)->get()->groupBy('employee_id');

        $benefits = EmployeeBenefit::query()
            ->with('program')
            ->whereIn('employee_id', $employees->pluck('id'))
            ->whereHas('program', fn ($q) => $q->where('is_active', true)->whereIn('payroll_mode', [BenefitProgram::MODE_EARNING, BenefitProgram::MODE_CONTRIBUTION]))
            ->get()
            ->filter(fn (EmployeeBenefit $b) => $b->isEffectiveDuring($period->start_date, $period->end_date))
            ->groupBy('employee_id');

        // For the 2nd cut-off of a semi-monthly month, pull each employee's actual 1st-cutoff SSS-able earnings
        // so SSS MSC reflects combined monthly earnings across both cut-offs.
        $priorCutoffEarnings = $this->priorCutoffEarnings($period, $employees->pluck('id'));

        $totals = ['gross' => 0.0, 'deductions' => 0.0, 'net' => 0.0, 'employer' => 0.0];
        foreach ($employees as $employee) {
            $data = $this->calculator->compute(
                $employee,
                $period,
                $dtrs->get($employee->id, collect()),
                $leaves,
                $adjustments->get($employee->id, collect()),
                $benefits->get($employee->id, collect()),
                $priorCutoffEarnings->get($employee->id),
            );

            $payslip = $run->payslips()->create($data);

            $totals['gross'] += (float) $payslip->gross_pay;
            $totals['deductions'] += $payslip->totalDeductions();
            $totals['net'] += (float) $payslip->net_pay;
            $totals['employer'] += $payslip->employerContributions();
        }

        $run->update([
            'headcount' => $employees->count(),
            'gross_total' => round($totals['gross'], 2),
            'deduction_total' => round($totals['deductions'], 2),
            'net_total' => round($totals['net'], 2),
            'employer_total' => round($totals['employer'], 2),
            'computed_by' => $userId,
            'computed_at' => now(),
        ]);
        $run->update(['warnings' => $this->preflight($run->fresh())]);
    }

    /**
     * Each employee's actual SSS-able earnings from the 1st cut-off of the same month, when computing
     * a 2nd cut-off. Returns an empty collection on 1st cut-offs or when no 1st cut-off run exists yet.
     *
     * @param  Collection<int, int>  $employeeIds
     * @return Collection<int, float>
     */
    protected function priorCutoffEarnings(PayrollPeriod $period, Collection $employeeIds): Collection
    {
        if (! $period->isSemiMonthly() || ! $period->isSecondCutoff() || $employeeIds->isEmpty()) {
            return collect();
        }

        $monthStart = $period->start_date->copy()->startOfMonth()->toDateString();
        $midMonth = $period->start_date->copy()->day(15)->toDateString();

        $firstPeriod = PayrollPeriod::query()
            ->withoutEntityScope()
            ->where('entity_id', $period->entity_id)
            ->where('frequency', PayrollPeriod::FREQUENCY_SEMI_MONTHLY)
            ->whereBetween('start_date', [$monthStart, $midMonth])
            ->first();

        $firstRun = $firstPeriod?->activeRun()->first();
        if (! $firstRun) {
            return collect();
        }

        $overpayments = $firstRun->adjustments()
            ->where('kind', PayrollAdjustment::KIND_DEDUCTION)
            ->where('category', 'overpayment')
            ->whereIn('employee_id', $employeeIds)
            ->get(['employee_id', 'amount'])
            ->groupBy('employee_id')
            ->map(fn ($rows) => (float) $rows->sum('amount'));

        return $firstRun->payslips()
            ->whereIn('employee_id', $employeeIds)
            ->get(['employee_id', 'basic_pay', 'absences', 'tardiness', 'unpaid_leave', 'ot_pay', 'holiday_pay', 'night_diff_pay', 'taxable_allowances'])
            ->mapWithKeys(function (Payslip $p) use ($overpayments) {
                $basicEarned = (float) $p->basic_pay - (float) $p->absences - (float) $p->tardiness - (float) $p->unpaid_leave;
                $sssable = max(0.0, $basicEarned + (float) $p->ot_pay + (float) $p->holiday_pay + (float) $p->night_diff_pay + (float) $p->taxable_allowances - ($overpayments[$p->employee_id] ?? 0.0));

                return [$p->employee_id => round($sssable, 2)];
            });
    }

    protected function unlockTimeRecords(PayrollRun $run): void
    {
        DtrEntry::query()
            ->withoutEntityScope()
            ->where('payroll_period_id', $run->payroll_period_id)
            ->where('status', DtrEntry::STATUS_LOCKED)
            ->update(['status' => DtrEntry::STATUS_APPROVED]);
    }

    protected function nextRunNo(PayrollPeriod $period): string
    {
        $base = 'PR-'.$period->code;
        $taken = PayrollRun::query()->withoutEntityScope()->where('entity_id', $period->entity_id)->where('run_no', 'like', $base.'%')->count();

        return $taken === 0 ? $base : $base.'-'.($taken + 1);
    }

    protected function assertStatus(PayrollRun $run, string $expected, string $action): void
    {
        if ($run->status !== $expected) {
            throw ValidationException::withMessages([
                'status' => "Only a {$expected} payroll can be {$action}. This one is {$run->status}.",
            ]);
        }
    }

    /**
     * @return array{account_id: int, debit: float, credit: float, memo: string}|null
     */
    protected function line(string $key, float $debit, float $credit, string $memo): ?array
    {
        if (round($debit, 2) == 0 && round($credit, 2) == 0) {
            return null;
        }

        return ['account_id' => $this->account($key)->id, 'debit' => round($debit, 2), 'credit' => round($credit, 2), 'memo' => $memo];
    }

    /**
     * Payroll GL account by its config key. Accounts the chart is missing are added under the configured type.
     */
    protected function account(string $key): Account
    {
        $cfg = config("people.payroll.accounts.{$key}");
        $account = Account::query()->where('code', $cfg['code'])->first();
        if ($account) {
            return $account;
        }

        $type = AccountType::query()->where('name', $cfg['type'])->first();
        if (! $type) {
            throw ValidationException::withMessages([
                'status' => "GL account {$cfg['code']} {$cfg['name']} is missing from the chart of accounts.",
            ]);
        }

        return Account::query()->create([
            'code' => $cfg['code'],
            'name' => $cfg['name'],
            'account_type_id' => $type->id,
            'is_postable' => true,
            'is_active' => true,
        ]);
    }

    /**
     * Create the journal entry, reporting accounting setup problems (e.g. a closed period) as validation errors.
     */
    protected function journalEntry(array $data, array $lines, User $user): JournalEntry
    {
        try {
            return $this->journalPostingService->create($data, $lines, $user);
        } catch (AccountingException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage().' Open it in Accounting, then try again.']);
        }
    }

    protected function journal(): Journal
    {
        return Journal::query()->where('code', 'GJ')->first()
            ?? throw ValidationException::withMessages(['status' => 'The General Journal (GJ) is not set up in Accounting.']);
    }

    /**
     * The pay day of a cut-off ending on $periodEnd, paid on day $day of the month ("0" = last day of the month). A day
     * earlier than the cut-off's end falls in the next month (16th–end paid on the 5th = the 5th of the next month).
     * With $isHoliday given, a pay day on a holiday moves to the working day before and one on a Sunday to the next
     * working day (Employee Handbook, Pay Day and Paychecks).
     *
     * @param  (callable(Carbon): bool)|null  $isHoliday
     */
    public static function payDay(Carbon $periodEnd, int $day, ?callable $isHoliday = null): Carbon
    {
        $end = $periodEnd->copy()->startOfDay();
        $date = $day === 0 ? $end->copy()->endOfMonth()->startOfDay() : $end->copy()->day(min($day, $end->daysInMonth));
        if ($date->lt($end)) {
            $next = $end->copy()->startOfMonth()->addMonthNoOverflow();
            $date = $next->day(min($day, $next->daysInMonth));
        }

        if (! $isHoliday) {
            return $date;
        }

        $working = fn (Carbon $d) => ! $d->isSunday() && ! $isHoliday($d);
        if ($date->isSunday()) {
            while (! $working($date)) {
                $date->addDay();
            }
        } else {
            while (! $working($date)) {
                $date->subDay();
            }
        }

        return $date;
    }
}
