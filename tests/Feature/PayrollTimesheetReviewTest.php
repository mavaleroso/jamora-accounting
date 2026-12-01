<?php

use App\Models\AttendanceRequest;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Database\Seeders\AccountingSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-10-16 09:00:00');

    $this->entity = Entity::create([
        'code' => 'REV-BR',
        'name' => 'Review Clinic',
        'type' => 'branch',
        'status' => 'active',
        'currency' => 'PHP',
    ]);
    $this->seed(AccountingSetupSeeder::class);

    foreach (['payroll.view', 'payroll.manage', 'payroll.run', 'attendance.view', 'attendance.manage', 'requests.approve'] as $p) {
        Permission::findOrCreate($p, 'web');
    }

    $this->admin = User::factory()->create(['email' => 'admin-rev@test.ph']);
    $this->admin->assignRole(
        Role::findOrCreate('Admin', 'web')->syncPermissions([
            'payroll.view', 'payroll.manage', 'payroll.run', 'attendance.view', 'attendance.manage', 'requests.approve',
        ])
    );
    $this->admin->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->accountant = User::factory()->create(['email' => 'acct-rev@test.ph']);
    $this->accountant->assignRole(
        Role::findOrCreate('Accountant', 'web')->syncPermissions(['payroll.view', 'payroll.manage'])
    );
    $this->accountant->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->viewer = User::factory()->create(['email' => 'viewer-rev@test.ph']);
    $this->viewer->assignRole(Role::findOrCreate('Viewer', 'web')->syncPermissions(['payroll.view']));
    $this->viewer->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->readyEmployee = Employee::create([
        'entity_id' => $this->entity->id,
        'employee_code' => 'E-101',
        'firstname' => 'Ana',
        'lastname' => 'Cruz',
        'employment_status' => 'active',
        'is_active' => true,
        'rest_days' => ['sun'],
        'hire_date' => '2025-01-01',
        'pay_type' => 'monthly',
        'basic_pay' => 26000,
    ]);

    $this->issueEmployee = Employee::create([
        'entity_id' => $this->entity->id,
        'employee_code' => 'E-102',
        'firstname' => 'Ben',
        'lastname' => 'Diaz',
        'employment_status' => 'active',
        'is_active' => true,
        'rest_days' => ['sun'],
        'hire_date' => '2025-01-01',
        'pay_type' => 'monthly',
        'basic_pay' => 24000,
    ]);

    $this->period = PayrollPeriod::create([
        'entity_id' => $this->entity->id,
        'code' => 'PP-2026-10-A',
        'frequency' => 'semi_monthly',
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-15',
        'pay_date' => '2026-10-15',
        'status' => 'open',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

function seedApprovedCutoff(Employee $employee, array $skipDates = []): void
{
    foreach (CarbonPeriod::create('2026-10-01', '2026-10-15') as $day) {
        $d = $day->toDateString();
        if ($day->isSunday() || in_array($d, $skipDates, true)) {
            continue;
        }
        DtrEntry::create([
            'entity_id' => $employee->entity_id,
            'employee_id' => $employee->id,
            'work_date' => $d,
            'status' => DtrEntry::STATUS_APPROVED,
            'time_in' => '09:00:00',
            'time_out' => '18:00:00',
            'regular_hours' => 8,
            'attendance_status' => 'present',
            'is_absent' => false,
            'day_type' => 'regular',
        ]);
    }
}

test('timesheet review reports open, incomplete, missing days and pending requests per employee', function () {
    // Ana has every working day approved.
    seedApprovedCutoff($this->readyEmployee);

    // Ben has 1 open ready day, 1 incomplete day, 1 missing day (Oct 15), and 1 pending OT request.
    seedApprovedCutoff($this->issueEmployee, ['2026-10-13', '2026-10-14', '2026-10-15']);

    DtrEntry::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->issueEmployee->id,
        'work_date' => '2026-10-13',
        'status' => DtrEntry::STATUS_OPEN,
        'time_in' => '09:00:00',
        'time_out' => '18:00:00',
        'regular_hours' => 8,
        'attendance_status' => 'present',
        'is_absent' => false,
        'day_type' => 'regular',
    ]);

    DtrEntry::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->issueEmployee->id,
        'work_date' => '2026-10-14',
        'status' => DtrEntry::STATUS_OPEN,
        'time_in' => '09:00:00',
        'time_out' => null,
        'regular_hours' => 0,
        'attendance_status' => 'incomplete',
        'is_absent' => false,
        'day_type' => 'regular',
    ]);

    AttendanceRequest::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->issueEmployee->id,
        'request_type' => AttendanceRequest::TYPE_OVERTIME,
        'work_date' => '2026-10-13',
        'requested_ot_hours' => 2,
        'reason' => 'Month-end close',
        'status' => 'pending',
    ]);

    $response = $this->actingAs($this->admin)
        ->withSession(['current_entity_id' => $this->entity->id])
        ->getJson("/payroll/runs/periods/{$this->period->id}/timesheet-review");

    $response->assertOk()
        ->assertJsonPath('summary.employees', 2)
        ->assertJsonPath('summary.ready_employees', 1)
        ->assertJsonPath('summary.employees_with_issues', 1)
        ->assertJsonPath('summary.open', 2)
        ->assertJsonPath('summary.ready_to_approve', 1)
        ->assertJsonPath('summary.incomplete', 1)
        ->assertJsonPath('summary.missing_days', 1)
        ->assertJsonPath('summary.past_missing_days', 1)
        ->assertJsonPath('summary.pending_requests', 1)
        ->assertJsonPath('summary.is_ready', false)
        ->assertJsonPath('past_missing_dates', ['2026-10-15']);

    // Employees needing attention are sorted first.
    $employees = $response->json('employees');
    expect($employees[0]['employee']['id'])->toBe($this->issueEmployee->id)
        ->and($employees[0]['status'])->toBe('needs_attention')
        ->and($employees[1]['employee']['id'])->toBe($this->readyEmployee->id)
        ->and($employees[1]['status'])->toBe('ready');
});

test('accountant can view timesheet review but cannot close missing days', function () {
    seedApprovedCutoff($this->readyEmployee);
    seedApprovedCutoff($this->issueEmployee, ['2026-10-15']);

    // Accountant can inspect timesheet review before computing draft payroll.
    $this->actingAs($this->accountant)
        ->withSession(['current_entity_id' => $this->entity->id])
        ->getJson("/payroll/runs/periods/{$this->period->id}/timesheet-review")
        ->assertOk()
        ->assertJsonPath('summary.missing_days', 1);

    // Accountant cannot close missing days (requires attendance.manage).
    $this->actingAs($this->accountant)
        ->withSession(['current_entity_id' => $this->entity->id])
        ->post("/payroll/runs/periods/{$this->period->id}/close-missing-days")
        ->assertForbidden();

    // Viewer without payroll.manage|payroll.run cannot access timesheet review.
    $this->actingAs($this->viewer)
        ->withSession(['current_entity_id' => $this->entity->id])
        ->getJson("/payroll/runs/periods/{$this->period->id}/timesheet-review")
        ->assertForbidden();
});

test('admin can close past missing days, approve open days, and proceed to compute payroll', function () {
    seedApprovedCutoff($this->readyEmployee);
    seedApprovedCutoff($this->issueEmployee, ['2026-10-15']);

    $asAdmin = fn () => $this->actingAs($this->admin)->withSession(['current_entity_id' => $this->entity->id]);

    // Close the past missing working day (Oct 15) directly from the review workflow.
    $asAdmin()
        ->post("/payroll/runs/periods/{$this->period->id}/close-missing-days")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Missing day is now recorded (open absent) — approve all ready days for the period.
    $asAdmin()
        ->getJson("/payroll/runs/periods/{$this->period->id}/timesheet-review")
        ->assertOk()
        ->assertJsonPath('summary.missing_days', 0)
        ->assertJsonPath('summary.open', 1)
        ->assertJsonPath('summary.ready_to_approve', 1);

    $asAdmin()
        ->post('/employee-management/attendance/approve-bulk', [
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-15',
            'employee_ids' => [$this->readyEmployee->id, $this->issueEmployee->id],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Now the entire cut-off is ready for payroll.
    $asAdmin()
        ->getJson("/payroll/runs/periods/{$this->period->id}/timesheet-review")
        ->assertOk()
        ->assertJsonPath('summary.is_ready', true)
        ->assertJsonPath('summary.ready_employees', 2)
        ->assertJsonPath('summary.employees_with_issues', 0);

    // Proceed to compute payroll.
    $asAdmin()
        ->post("/payroll/runs/periods/{$this->period->id}/compute")
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(PayrollRun::query()->where('payroll_period_id', $this->period->id)->first())
        ->not->toBeNull()
        ->status->toBe(PayrollRun::STATUS_DRAFT)
        ->headcount->toBe(2);
});
