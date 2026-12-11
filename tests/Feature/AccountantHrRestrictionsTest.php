<?php

use App\Enums\RoleEnum;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\PerformanceEvaluation;
use App\Models\ShiftRoster;
use App\Models\ShiftTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

/*
 * The Accountant role prepares finance and payroll but cannot:
 *  - Add or edit employee records
 *  - Maintain the shift library, roster or publish schedules
 *  - Add time records or approve/manage timesheets
 *  - Write or share performance reviews
 *
 * Read-only visibility (roster, attendance/timesheets for payroll) and own self-service
 * (clocking in/out, acknowledging own shared reviews) remain intact.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-10-14 09:00:00');
    config(['attendance.geofence_enabled' => false]);

    $this->entity = Entity::create(['code' => 'A_JAMORA', 'name' => 'A. Jamora Optical', 'is_active' => true]);
    $this->shift = ShiftTemplate::ensureDefault($this->entity->id);

    $make = function (RoleEnum $role, string $code) {
        $user = User::factory()->create();
        $user->assignRole($role->value);
        $user->entities()->attach($this->entity->id, ['is_default' => true]);
        $employee = Employee::create([
            'entity_id' => $this->entity->id,
            'user_id' => $user->id,
            'employee_code' => $code,
            'firstname' => $code,
            'lastname' => 'Test',
            'employment_status' => 'active',
            'employment_type' => 'regular',
            'pay_type' => 'monthly',
            'basic_pay' => 30000,
            'rest_days' => [0],
            'is_active' => true,
        ]);

        return [$user, $employee];
    };

    [$this->owner, $this->ownerEmployee] = $make(RoleEnum::Admin, 'OWN');
    [$this->accountant, $this->accountantEmployee] = $make(RoleEnum::Accountant, 'ACC');
    [$this->staff, $this->staffEmployee] = $make(RoleEnum::Employee, 'STF');

    $this->as = fn (User $user) => $this->actingAs($user)->withSession(['current_entity_id' => $this->entity->id]);
});

afterEach(fn () => Carbon::setTestNow());

test('accountant cannot add, edit, or delete employee records', function () {
    ($this->as)($this->accountant)->get('/libraries/employees')->assertForbidden();
    ($this->as)($this->accountant)->post('/libraries/employees', [
        'employee_code' => 'NEW-1',
        'firstname' => 'New',
        'lastname' => 'Hire',
        'employment_status' => 'active',
        'employment_type' => 'regular',
        'pay_type' => 'monthly',
        'basic_pay' => 20000,
        'account' => 'new',
        'username' => 'newhire',
        'password' => 'Secret-pass-123',
    ])->assertForbidden();
    ($this->as)($this->accountant)->put("/libraries/employees/{$this->staffEmployee->id}", [
        'employee_code' => 'STF',
        'firstname' => 'Edited',
        'lastname' => 'Test',
        'employment_status' => 'active',
        'employment_type' => 'regular',
        'pay_type' => 'monthly',
        'basic_pay' => 35000,
    ])->assertForbidden();
    ($this->as)($this->accountant)->delete("/libraries/employees/{$this->staffEmployee->id}")->assertForbidden();

    // Admin can still manage employee records.
    ($this->as)($this->owner)->get('/libraries/employees')->assertOk();
});

test('accountant cannot manage shift library, edit roster, or publish schedules, but can view roster read-only', function () {
    // Shift library is blocked.
    ($this->as)($this->accountant)->get('/libraries/shifts')->assertForbidden();
    ($this->as)($this->accountant)->post('/libraries/shifts', [
        'code' => 'MID',
        'name' => 'Mid Shift',
        'start_time' => '10:00',
        'end_time' => '19:00',
        'break_minutes' => 60,
        'grace_minutes' => 5,
    ])->assertForbidden();
    ($this->as)($this->accountant)->put("/libraries/shifts/{$this->shift->id}", [
        'code' => 'REG',
        'name' => 'Changed',
        'start_time' => '08:00',
        'end_time' => '17:00',
        'break_minutes' => 60,
        'grace_minutes' => 0,
        'is_active' => true,
        'is_default' => true,
    ])->assertForbidden();
    ($this->as)($this->accountant)->delete("/libraries/shifts/{$this->shift->id}")->assertForbidden();

    $roster = ShiftRoster::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->staffEmployee->id,
        'roster_date' => '2026-10-15',
        'shift_name' => 'Regular Day Shift',
        'shift_start' => '09:00:00',
        'shift_end' => '18:00:00',
        'break_minutes' => 60,
        'grace_minutes' => 0,
        'status' => ShiftRoster::STATUS_DRAFT,
    ]);

    // Roster view is read-only; all mutations are forbidden even though Accountant holds payroll.manage.
    ($this->as)($this->accountant)->get('/employee-management/roster?week_start=2026-10-12')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('employee-management/roster/page')
            ->where('canManageShifts', false)
            ->where('canManageRoster', false));

    ($this->as)($this->accountant)->post('/employee-management/roster', [
        'employee_id' => $this->staffEmployee->id,
        'roster_date' => '2026-10-16',
        'shift_name' => 'Regular Day Shift',
        'shift_start' => '09:00',
        'shift_end' => '18:00',
    ])->assertForbidden();
    ($this->as)($this->accountant)->post('/employee-management/roster/publish', ['week_start' => '2026-10-12'])->assertForbidden();
    ($this->as)($this->accountant)->post('/employee-management/roster/copy-previous-week', ['week_start' => '2026-10-19'])->assertForbidden();
    ($this->as)($this->accountant)->delete("/employee-management/roster/{$roster->id}")->assertForbidden();
    expect($roster->fresh()->status)->toBe(ShiftRoster::STATUS_DRAFT);

    // Admin can still manage shifts and publish rosters.
    ($this->as)($this->owner)->get('/libraries/shifts')->assertOk();
    ($this->as)($this->owner)->post('/employee-management/roster/publish', ['week_start' => '2026-10-12'])->assertSessionHasNoErrors();
    expect($roster->fresh()->status)->toBe(ShiftRoster::STATUS_PUBLISHED);
});

test('accountant cannot add time records or approve timesheets, but can view team attendance read-only and punch own clock', function () {
    $dtr = DtrEntry::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->staffEmployee->id,
        'work_date' => '2026-10-13',
        'time_in' => '09:00:00',
        'time_out' => '18:00:00',
        'regular_hours' => 8,
        'attendance_status' => 'present',
        'status' => DtrEntry::STATUS_OPEN,
        'day_type' => 'regular',
    ]);

    // Attendance page is read-only for team management, while keeping team visibility and own clock.
    ($this->as)($this->accountant)->get('/employee-management/attendance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('perspective.canManage', false)
            ->where('perspective.canViewTeam', true)
            ->where('perspective.hasSelf', true));

    // Manual time record entry (both Attendance and Payroll DTR) is forbidden.
    ($this->as)($this->accountant)->post('/employee-management/attendance/punch', [
        'employee_id' => $this->staffEmployee->id,
        'work_date' => '2026-10-12',
        'time_in' => '09:00',
        'time_out' => '18:00',
        'notes' => 'Trying to add time record',
    ])->assertForbidden();

    ($this->as)($this->accountant)->post('/payroll/dtr', [
        'employee_id' => $this->staffEmployee->id,
        'work_date' => '2026-10-12',
        'regular_hours' => 8,
    ])->assertForbidden();

    ($this->as)($this->accountant)->post('/payroll/dtr/import', [
        'file' => UploadedFile::fake()->createWithContent('dtr.csv', "employee_code,work_date,regular_hours\nSTF,2026-10-12,8\n"),
    ])->assertForbidden();

    // Timesheet approval, rejection, reopening, verification, daily close, and geofence are all forbidden.
    ($this->as)($this->accountant)->post("/employee-management/attendance/{$dtr->id}/approve")->assertForbidden();
    ($this->as)($this->accountant)->post("/employee-management/attendance/{$dtr->id}/reject", ['remarks' => 'Nope'])->assertForbidden();
    ($this->as)($this->accountant)->post("/employee-management/attendance/{$dtr->id}/reopen")->assertForbidden();
    ($this->as)($this->accountant)->post("/employee-management/attendance/{$dtr->id}/verify")->assertForbidden();
    ($this->as)($this->accountant)->post('/employee-management/attendance/approve-bulk', ['ids' => [$dtr->id]])->assertForbidden();
    ($this->as)($this->accountant)->post('/employee-management/attendance/reopen-bulk', [
        'date_from' => '2026-10-01',
        'date_to' => '2026-10-15',
        'employee_ids' => [$this->staffEmployee->id],
    ])->assertForbidden();
    ($this->as)($this->accountant)->post('/employee-management/attendance/daily-close', ['date' => '2026-10-12'])->assertForbidden();
    ($this->as)($this->accountant)->post('/employee-management/attendance/geofence', [
        'latitude' => 14.55,
        'longitude' => 121.02,
        'geofence_radius' => 200,
        'geofence_enforced' => true,
    ])->assertForbidden();

    expect($dtr->fresh()->status)->toBe(DtrEntry::STATUS_OPEN);

    // Accountant-only cannot punch; assigning the Employee role alongside Accountant enables self-service clock-in for self only.
    ($this->as)($this->accountant)->post('/employee-management/attendance/punch', [
        'employee_id' => $this->staffEmployee->id,
        'punch_type' => 'check_in',
    ])->assertForbidden();

    $this->accountant->assignRole(RoleEnum::Employee->value);
    ($this->as)($this->accountant)->post('/employee-management/attendance/punch', [
        'employee_id' => $this->staffEmployee->id,
        'punch_type' => 'check_in',
    ])->assertSessionHasNoErrors();
    expect(DtrEntry::query()->where('employee_id', $this->accountantEmployee->id)->whereDate('work_date', '2026-10-14')->exists())->toBeTrue()
        ->and(DtrEntry::query()->where('employee_id', $this->staffEmployee->id)->whereDate('work_date', '2026-10-14')->exists())->toBeFalse();

    // Admin can still approve timesheets.
    ($this->as)($this->owner)->post("/employee-management/attendance/{$dtr->id}/approve")->assertSessionHasNoErrors();
    expect($dtr->fresh()->status)->toBe(DtrEntry::STATUS_APPROVED);
});

test('accountant cannot write, edit, share, or delete performance reviews, but can acknowledge own shared review', function () {
    $ratings = ['quality' => 4, 'customer_service' => 5, 'attendance' => 4, 'teamwork' => 4, 'compliance' => 4, 'initiative' => 4];
    $draft = PerformanceEvaluation::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->staffEmployee->id,
        'evaluator_id' => $this->owner->id,
        'review_type' => 'periodic',
        'period_start' => '2026-01-01',
        'period_end' => '2026-09-30',
        'review_date' => '2026-10-14',
        'ratings' => $ratings,
        'overall_rating' => 4.17,
        'status' => PerformanceEvaluation::STATUS_DRAFT,
    ]);

    ($this->as)($this->accountant)->post('/employee-management/performance', [
        'employee_id' => $this->staffEmployee->id,
        'review_type' => 'periodic',
        'period_start' => '2026-01-01',
        'period_end' => '2026-09-30',
        'review_date' => '2026-10-14',
        'ratings' => $ratings,
    ])->assertForbidden();
    ($this->as)($this->accountant)->put("/employee-management/performance/{$draft->id}", [
        'employee_id' => $this->staffEmployee->id,
        'review_type' => 'periodic',
        'period_start' => '2026-01-01',
        'period_end' => '2026-09-30',
        'review_date' => '2026-10-14',
        'ratings' => $ratings,
    ])->assertForbidden();
    ($this->as)($this->accountant)->post("/employee-management/performance/{$draft->id}/share")->assertForbidden();
    ($this->as)($this->accountant)->delete("/employee-management/performance/{$draft->id}")->assertForbidden();

    // Accountant can still read and acknowledge their own shared review.
    $ownReview = PerformanceEvaluation::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->accountantEmployee->id,
        'evaluator_id' => $this->owner->id,
        'review_type' => 'periodic',
        'period_start' => '2026-01-01',
        'period_end' => '2026-09-30',
        'review_date' => '2026-10-14',
        'ratings' => $ratings,
        'overall_rating' => 4.17,
        'status' => PerformanceEvaluation::STATUS_SHARED,
        'shared_at' => now(),
    ]);

    // Accountant-only has no Employee POV; with Employee role assigned alongside Accountant, they can read and acknowledge their own shared review.
    ($this->as)($this->accountant)->get('/employee-management/performance')->assertForbidden();

    $this->accountant->assignRole(RoleEnum::Employee->value);
    ($this->as)($this->accountant)->get('/employee-management/performance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('evaluations', 1));
    ($this->as)($this->accountant)->post("/employee-management/performance/{$ownReview->id}/acknowledge", [
        'employee_comments' => 'Noted, thank you.',
    ])->assertSessionHasNoErrors();
    expect($ownReview->fresh()->status)->toBe(PerformanceEvaluation::STATUS_ACKNOWLEDGED);
});

test('the restriction migration revokes the five HR management permissions from an existing Accountant role', function () {
    $accountantRole = Role::findByName(RoleEnum::Accountant->value, 'web');
    $restricted = ['libraries.employees.manage', 'libraries.shifts.manage', 'roster.manage', 'attendance.manage', 'evaluations.manage'];
    $accountantRole->givePermissionTo($restricted);

    (require database_path('migrations/2026_12_01_100000_restrict_accountant_hr_permissions.php'))->up();

    $accountantRole->refresh();
    foreach ($restricted as $permission) {
        expect($accountantRole->hasPermissionTo($permission))->toBeFalse("Migration should revoke {$permission}");
    }
    expect($accountantRole->hasPermissionTo('payroll.manage'))->toBeTrue();
});
