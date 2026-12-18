<?php

use App\Models\BenefitProgram;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\EmployeeBenefit;
use App\Models\Entity;
use App\Models\Holiday;
use App\Models\JournalEntry;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\People\AttendanceCalculator;
use App\Support\SystemSettings;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Database\Seeders\AccountingSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-10-02 15:00:00');

    $this->entity = Entity::create(['code' => 'JAM_OPTICUS', 'name' => 'JAM Opticus Corp.', 'type' => 'branch', 'status' => 'active', 'currency' => 'PHP']);
    $this->seed(AccountingSetupSeeder::class);

    $perms = ['payroll.view', 'payroll.manage', 'payroll.run', 'admin.system-settings.manage'];
    foreach ($perms as $p) {
        Permission::findOrCreate($p, 'web');
    }
    $this->user = User::factory()->create(['firstname' => 'Mylene', 'lastname' => 'Jamora', 'email' => 'mylene@jamopticus.ph']);
    $this->user->assignRole(Role::findOrCreate('Admin', 'web')->syncPermissions($perms));
    $this->user->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->as = fn () => $this->actingAs($this->user)->withSession(['current_entity_id' => $this->entity->id]);

    $this->mylene = Employee::create([
        'entity_id' => $this->entity->id, 'employee_code' => '22', 'firstname' => 'Mylene', 'lastname' => 'Jamora',
        'department' => 'HUMAN RESOURCES', 'pay_type' => 'monthly', 'basic_pay' => 24999.78,
        'employment_status' => 'active', 'is_active' => true, 'is_timekeeping_exempt' => true, 'rest_days' => [0],
        'hire_date' => '2024-01-01',
        'contribution_settings' => [
            'sss' => ['mode' => 'none'],
            'philhealth' => ['mode' => 'none'],
            'pagibig' => ['mode' => 'none'],
            'withholding_tax' => ['mode' => 'none'],
        ],
    ]);

    $deMinimis = BenefitProgram::create([
        'code' => 'DE_MINIMIS', 'name' => 'Monthly De Minimis Benefits', 'category' => 'allowance',
        'payroll_mode' => 'earning', 'contribution_basis' => 'fixed', 'is_taxable' => false, 'is_active' => true,
    ]);
    EmployeeBenefit::create([
        'employee_id' => $this->mylene->id, 'benefit_program_id' => $deMinimis->id,
        'participation_status' => 'active', 'employee_share' => 0, 'employer_share' => 25000.00,
        'payroll_treatment' => 'earning', 'effective_date' => '2026-01-01',
    ]);

    $this->sheila = Employee::create([
        'entity_id' => $this->entity->id, 'employee_code' => '42', 'firstname' => 'Sheila Mae', 'lastname' => 'Cabunagan',
        'department' => 'OPERATIONS (GT)', 'pay_type' => 'monthly', 'basic_pay' => 12389.58,
        'employment_status' => 'active', 'is_active' => true, 'rest_days' => [0], 'hire_date' => '2024-01-01',
    ]);
    $this->roselyn = Employee::create([
        'entity_id' => $this->entity->id, 'employee_code' => '20', 'firstname' => 'Roselyn', 'lastname' => 'Carillo',
        'department' => 'OPERATIONS (GT)', 'pay_type' => 'monthly', 'basic_pay' => 12389.58,
        'employment_status' => 'active', 'is_active' => true, 'rest_days' => [0], 'hire_date' => '2024-01-01',
    ]);
    $this->jeffrey = Employee::create([
        'entity_id' => $this->entity->id, 'employee_code' => '43', 'firstname' => 'Jeffrey', 'lastname' => 'Tanieo',
        'department' => 'WAREHOUSE (GT)', 'pay_type' => 'monthly', 'basic_pay' => 12389.58,
        'employment_status' => 'active', 'is_active' => true, 'rest_days' => [0], 'hire_date' => '2024-01-01',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function seedRangeDtrs(Employee $e, string $start, string $end, array $overrides = []): void
{
    foreach (CarbonPeriod::create($start, $end) as $day) {
        if ($day->isSunday()) {
            continue;
        }
        $date = $day->toDateString();
        DtrEntry::create([
            'entity_id' => $e->entity_id, 'employee_id' => $e->id, 'work_date' => $date,
            'status' => DtrEntry::STATUS_APPROVED, 'time_in' => '09:00:00', 'time_out' => '18:00:00',
            'regular_hours' => 8, 'attendance_status' => 'present', 'is_absent' => false, 'day_type' => 'regular',
            ...($overrides[$date] ?? []),
        ]);
    }
}

test('reproduces actual JAM Opticus Sept 1-15 and Sept 16-30 payrolls, GL posting, and printable sheet', function () {
    // --- Sept 1-15 (1st cut-off): zero statutory deductions, manual loan adjustments ---
    $p1 = PayrollPeriod::create([
        'entity_id' => $this->entity->id, 'code' => 'PP-2026-09-1', 'frequency' => 'semi_monthly',
        'start_date' => '2026-09-01', 'end_date' => '2026-09-15', 'pay_date' => '2026-09-20', 'status' => 'open',
    ]);
    // Notice: Mylene has NO DTR entries (is_timekeeping_exempt = true) and still approves cleanly.
    seedRangeDtrs($this->sheila, '2026-09-01', '2026-09-15', [
        '2026-09-02' => ['attendance_status' => 'absent', 'is_absent' => true, 'regular_hours' => 0, 'time_in' => null, 'time_out' => null],
        '2026-09-03' => ['tardiness_minutes' => 238], // 238 * 475/480 = 235.52
    ]);
    seedRangeDtrs($this->roselyn, '2026-09-01', '2026-09-15', [
        '2026-09-02' => ['attendance_status' => 'absent', 'is_absent' => true, 'regular_hours' => 0, 'time_in' => null, 'time_out' => null],
        '2026-09-03' => ['tardiness_minutes' => 93], // 93 * 475/480 = 92.03
    ]);
    seedRangeDtrs($this->jeffrey, '2026-09-01', '2026-09-15', [
        '2026-09-03' => ['tardiness_minutes' => 15], // 15 * 475/480 = 14.84
    ]);

    ($this->as)()->post("/payroll/runs/periods/{$p1->id}/compute")->assertSessionHasNoErrors();
    $run1 = PayrollRun::where('payroll_period_id', $p1->id)->firstOrFail();

    // Add manual loan adjustments matching the Sept 1-15 sheet.
    ($this->as)()->post("/payroll/runs/{$run1->id}/adjustments", ['employee_id' => $this->sheila->id, 'category' => 'company_loan', 'amount' => 250.00])->assertSessionHasNoErrors();
    ($this->as)()->post("/payroll/runs/{$run1->id}/adjustments", ['employee_id' => $this->roselyn->id, 'category' => 'company_loan', 'amount' => 532.07])->assertSessionHasNoErrors();
    ($this->as)()->post("/payroll/runs/{$run1->id}/adjustments", ['employee_id' => $this->jeffrey->id, 'category' => 'company_loan', 'amount' => 250.00])->assertSessionHasNoErrors();

    $slips1 = $run1->payslips()->get()->keyBy('employee_id');
    expect((float) $slips1[$this->mylene->id]->net_pay)->toBe(24999.89)
        ->and((float) $slips1[$this->mylene->id]->withholding_tax)->toBe(0.0)
        ->and((float) $slips1[$this->sheila->id]->net_pay)->toBe(5234.27)
        ->and((float) $slips1[$this->roselyn->id]->net_pay)->toBe(5095.69)
        ->and((float) $slips1[$this->jeffrey->id]->net_pay)->toBe(5929.95)
        ->and((float) $slips1[$this->jeffrey->id]->sss)->toBe(0.0)
        ->and((float) $slips1[$this->jeffrey->id]->philhealth)->toBe(0.0)
        ->and((float) $slips1[$this->jeffrey->id]->pagibig)->toBe(0.0);

    // Approves cleanly even though Mylene has zero DTRs!
    ($this->as)()->post("/payroll/runs/{$run1->id}/approve")->assertSessionHasNoErrors();
    expect($run1->fresh()->status)->toBe('approved');

    // --- Sept 16-30 (2nd cut-off): SSS uses combined Sept actual earnings, PhilHealth = 250, Pag-IBIG = 200 ---
    $p2 = PayrollPeriod::create([
        'entity_id' => $this->entity->id, 'code' => 'PP-2026-09-2', 'frequency' => 'semi_monthly',
        'start_date' => '2026-09-16', 'end_date' => '2026-09-30', 'pay_date' => '2026-10-05', 'status' => 'open',
    ]);
    seedRangeDtrs($this->sheila, '2026-09-16', '2026-09-30', [
        '2026-09-17' => ['attendance_status' => 'absent', 'is_absent' => true, 'regular_hours' => 0, 'time_in' => null, 'time_out' => null],
        '2026-09-18' => ['tardiness_minutes' => 377], // 377 * 475/480 = 373.07
    ]);
    seedRangeDtrs($this->roselyn, '2026-09-16', '2026-09-30', [
        '2026-09-18' => ['tardiness_minutes' => 608], // 608 * 475/480 = 601.67
    ]);
    seedRangeDtrs($this->jeffrey, '2026-09-16', '2026-09-30', [
        '2026-09-18' => ['tardiness_minutes' => 15], // 14.84
    ]);

    ($this->as)()->post("/payroll/runs/periods/{$p2->id}/compute")->assertSessionHasNoErrors();
    $run2 = PayrollRun::where('payroll_period_id', $p2->id)->firstOrFail();

    ($this->as)()->post("/payroll/runs/{$run2->id}/adjustments", ['employee_id' => $this->sheila->id, 'category' => 'company_loan', 'amount' => 250.00])->assertSessionHasNoErrors();
    ($this->as)()->post("/payroll/runs/{$run2->id}/adjustments", ['employee_id' => $this->roselyn->id, 'category' => 'company_loan', 'amount' => 532.07])->assertSessionHasNoErrors();
    ($this->as)()->post("/payroll/runs/{$run2->id}/adjustments", ['employee_id' => $this->jeffrey->id, 'category' => 'company_loan', 'amount' => 250.00])->assertSessionHasNoErrors();

    $slips2 = $run2->payslips()->get()->keyBy('employee_id');
    expect((float) $slips2[$this->mylene->id]->net_pay)->toBe(24999.89)
        ->and((float) $slips2[$this->sheila->id]->sss)->toBe(550.0)         // MSC 11,000 from combined Sept earnings (10,830.99)
        ->and((float) $slips2[$this->sheila->id]->philhealth)->toBe(250.0)  // Fixed 250
        ->and((float) $slips2[$this->sheila->id]->pagibig)->toBe(200.0)
        ->and((float) $slips2[$this->sheila->id]->net_pay)->toBe(4096.72)
        ->and((float) $slips2[$this->roselyn->id]->sss)->toBe(550.0)        // MSC 11,000 from combined Sept earnings (11,220.88)
        ->and((float) $slips2[$this->roselyn->id]->net_pay)->toBe(4061.05)
        ->and((float) $slips2[$this->jeffrey->id]->sss)->toBe(625.0)        // MSC 12,500 from combined Sept earnings (12,359.90)
        ->and((float) $slips2[$this->jeffrey->id]->net_pay)->toBe(4854.95);

    // Approve & post: verify GL splits company loans to 1150 Advances to Employees.
    ($this->as)()->post("/payroll/runs/{$run2->id}/approve")->assertSessionHasNoErrors();
    ($this->as)()->post("/payroll/runs/{$run2->id}/post")->assertSessionHasNoErrors();

    $entry = JournalEntry::with('lines.account')->findOrFail($run2->fresh()->journal_entry_id);
    $byCode = $entry->lines->groupBy(fn ($l) => $l->account->code)->map(fn ($ls) => round($ls->sum('debit') - $ls->sum('credit'), 2));
    expect((float) $entry->total_debit)->toBe((float) $entry->total_credit)
        ->and($byCode['1150'])->toBe(-1032.07); // 250 + 532.07 + 250

    // Printable landscape Payroll Sheet renders departments, subtotals, and positive loan totals.
    ($this->as)()->get("/payroll/runs/{$run2->id}/sheet")
        ->assertOk()
        ->assertDontSee('sig-col')
        ->assertSee('JAM Opticus Corp.')
        ->assertSee('PERIOD COVERED: 09/16/2026 - 09/30/2026')
        ->assertSee('MONTHLY DE MINIMIS BENEFITS')
        ->assertSee('TOTAL MONTHLY SALARY')
        ->assertSee('Daily Allowance')
        ->assertSee('Absent late Deduction')
        ->assertSee('Approved/Reviewed by:')
        ->assertSee('Department: HUMAN RESOURCES')
        ->assertSee('Department: OPERATIONS (GT)')
        ->assertSee('Department: WAREHOUSE (GT)')
        ->assertSee('1,032.07')
        ->assertSee('38,012.61');
});

test('payroll sheet formats non-zero less adjustments as negative and puts holiday/rest-day pay in ot_amount', function () {
    $period = PayrollPeriod::create([
        'entity_id' => $this->entity->id, 'code' => 'PP-2026-11-2', 'frequency' => 'semi_monthly',
        'start_date' => '2026-11-16', 'end_date' => '2026-11-30', 'pay_date' => '2026-12-05', 'status' => 'open',
    ]);

    seedRangeDtrs($this->sheila, '2026-11-16', '2026-11-30', [
        '2026-11-30' => ['day_type' => 'regular_holiday'],
    ]);

    ($this->as)()->post("/payroll/runs/periods/{$period->id}/compute")->assertSessionHasNoErrors();
    $run = PayrollRun::where('payroll_period_id', $period->id)->firstOrFail();

    ($this->as)()->post("/payroll/runs/{$run->id}/adjustments", [
        'employee_id' => $this->sheila->id,
        'category' => 'other_deduction',
        'amount' => 475.00,
    ])->assertSessionHasNoErrors();

    $response = ($this->as)()->get("/payroll/runs/{$run->id}/sheet")->assertOk();
    $groups = $response->viewData('groups');
    $sheilaRow = collect($groups)->flatMap(fn ($g) => $g['rows'])->firstWhere('employee_code', '42');

    expect($sheilaRow['allow_bonus'])->toBe(0.0)
        ->and($sheilaRow['ot_amount'])->toBe(475.0)
        ->and($sheilaRow['absent_late_deduction'])->toBe(0.0)
        ->and($sheilaRow['adj_less'])->toBe(475.0);

    $response->assertSee('-475.00');
});

test('late punch on a scheduled regular holiday deducts tardiness and caps regular hours to schedule', function () {
    Holiday::firstOrCreate(
        ['holiday_date' => '2026-11-30', 'entity_id' => null],
        ['name' => 'Bonifacio Day', 'type' => 'regular', 'scope' => 'national']
    );

    $dtr = DtrEntry::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->sheila->id,
        'work_date' => '2026-11-30',
        'time_in' => '09:06:46',
        'break_out' => '12:09:01',
        'break_in' => '12:57:58',
        'time_out' => '18:06:51',
        'status' => DtrEntry::STATUS_APPROVED,
    ]);

    app(AttendanceCalculator::class)->compute($dtr)->save();
    $dtr->refresh();

    expect((float) $dtr->tardiness_minutes)->toBe(6.0)
        ->and((float) $dtr->regular_hours)->toBe(7.9)
        ->and($dtr->attendance_status)->toBe('late');

    $period = PayrollPeriod::create([
        'entity_id' => $this->entity->id, 'code' => 'PP-2026-11-2', 'frequency' => 'semi_monthly',
        'start_date' => '2026-11-16', 'end_date' => '2026-11-30', 'pay_date' => '2026-12-05', 'status' => 'open',
    ]);
    seedRangeDtrs($this->sheila, '2026-11-16', '2026-11-28');

    ($this->as)()->post("/payroll/runs/periods/{$period->id}/compute")->assertSessionHasNoErrors();
    $slip = PayrollRun::where('payroll_period_id', $period->id)->firstOrFail()->payslips()->where('employee_id', $this->sheila->id)->firstOrFail();

    expect((float) $slip->holiday_pay)->toBe(469.06)
        ->and((float) $slip->tardiness)->toBe(5.94);
});

test('admin can toggle payroll contribution schedule and philhealth mode in system settings', function () {
    ($this->as)()->put('/admin/system-settings/payroll', [
        'contribution_schedule' => 'split',
        'philhealth_mode' => 'statutory_5pct',
    ])->assertSessionHasNoErrors();

    expect(app(SystemSettings::class)->payrollContributionSchedule())->toBe('split')
        ->and(app(SystemSettings::class)->payrollPhilhealthMode())->toBe('statutory_5pct');
});

test('semi-monthly period generation can create only 1-15, only 16-end, or both cut-offs', function () {
    ($this->as)()->post('/payroll/periods/generate', [
        'month' => '2026-11',
        'months' => 1,
        'frequency' => 'semi_monthly',
        'cutoff' => 'first',
    ])->assertSessionHasNoErrors();

    expect(PayrollPeriod::where('code', 'PP-2026-11-1')->exists())->toBeTrue()
        ->and(PayrollPeriod::where('code', 'PP-2026-11-2')->exists())->toBeFalse();

    ($this->as)()->post('/payroll/periods/generate', [
        'month' => '2026-11',
        'months' => 1,
        'frequency' => 'semi_monthly',
        'cutoff' => 'second',
    ])->assertSessionHasNoErrors();

    expect(PayrollPeriod::where('code', 'PP-2026-11-2')->exists())->toBeTrue();

    ($this->as)()->post('/payroll/periods/generate', [
        'month' => '2026-12',
        'months' => 1,
        'frequency' => 'semi_monthly',
        'cutoff' => 'both',
    ])->assertSessionHasNoErrors();

    expect(PayrollPeriod::where('code', 'PP-2026-12-1')->exists())->toBeTrue()
        ->and(PayrollPeriod::where('code', 'PP-2026-12-2')->exists())->toBeTrue();
});
