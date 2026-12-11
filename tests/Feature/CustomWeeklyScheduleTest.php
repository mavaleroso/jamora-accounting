<?php

use App\Models\Employee;
use App\Models\Entity;
use App\Models\ShiftRoster;
use App\Models\User;
use App\Services\People\AttendanceCalculator;
use App\Support\EntityContext;
use Database\Seeders\CustomWeeklyScheduleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->centro = Entity::create(['code' => 'A_JAMORA', 'name' => 'A. Jamora Optical', 'is_active' => true]);
    $this->aljo = Entity::create(['code' => 'AL_JAMORA', 'name' => 'AL Jamora Optical', 'is_active' => true]);
    app(EntityContext::class)->clear();

    Permission::findOrCreate('roster.view', 'web');
    Permission::findOrCreate('roster.manage', 'web');

    $this->manager = User::factory()->create();
    $this->manager->assignRole(
        Role::findOrCreate('Admin', 'web')->syncPermissions(['roster.view', 'roster.manage'])
    );
    $this->manager->entities()->attach([$this->centro->id, $this->aljo->id]);
});

test('quick toggle cycles work, special duty highlight, and day-off while preserving lunch break', function () {
    $emp = Employee::create([
        'entity_id' => $this->centro->id,
        'employee_code' => '088',
        'firstname' => 'Juniza',
        'lastname' => 'Garcia',
        'employment_status' => 'active',
        'is_active' => true,
        'pay_type' => 'daily',
        'basic_pay' => 475,
        'break_start' => '11:00:00',
    ]);

    $as = fn () => $this->actingAs($this->manager)->withSession(['current_entity_id' => $this->centro->id]);

    // Set weekly lunch break to 12:00
    $as()->post('/employee-management/roster/weekly-break', [
        'employee_id' => $emp->id,
        'week_start' => '2026-11-09',
        'break_start' => '12:00',
    ])->assertSessionHasNoErrors();

    // Quick toggle Wednesday to Special Duty (green)
    $as()->post('/employee-management/roster/quick-toggle', [
        'employee_id' => $emp->id,
        'roster_date' => '2026-11-11',
        'mode' => 'duty',
        'duty_tag' => 'Duty',
    ])->assertSessionHasNoErrors();

    $wed = ShiftRoster::withoutEntityScope()->where('employee_id', $emp->id)->whereDate('roster_date', '2026-11-11')->sole();
    expect($wed->is_rest_day)->toBeFalse()
        ->and($wed->duty_tag)->toBe('Duty')
        ->and($wed->break_start)->toBe('12:00:00');

    // AttendanceCalculator honors the rostered lunch break override (12:00-13:00 instead of employee default 11:00)
    $schedule = app(AttendanceCalculator::class)->scheduleFor($emp, '2026-11-11');
    expect($schedule->breakStart)->toBe('12:00:00')
        ->and($schedule->breakEnd)->toBe('13:00:00');

    // Quick toggle Wednesday to Day-Off
    $as()->post('/employee-management/roster/quick-toggle', [
        'employee_id' => $emp->id,
        'roster_date' => '2026-11-11',
        'mode' => 'rest',
    ])->assertSessionHasNoErrors();

    $wed->refresh();
    expect($wed->is_rest_day)->toBeTrue()
        ->and($wed->duty_tag)->toBeNull()
        ->and($wed->break_start)->toBeNull();
});

test('custom weekly schedule seeder populates rotating day-offs, duty highlights, and mid-week lunch swap', function () {
    $garcia = Employee::create([
        'entity_id' => $this->centro->id, 'employee_code' => '088', 'firstname' => 'Juniza', 'lastname' => 'Garcia',
        'employment_status' => 'active', 'is_active' => true, 'pay_type' => 'daily', 'basic_pay' => 475,
    ]);
    $banias = Employee::create([
        'entity_id' => $this->centro->id, 'employee_code' => '122', 'firstname' => 'Leah', 'lastname' => 'Banias',
        'employment_status' => 'active', 'is_active' => true, 'pay_type' => 'daily', 'basic_pay' => 475,
    ]);
    $llena = Employee::create([
        'entity_id' => $this->aljo->id, 'employee_code' => '1107', 'firstname' => 'Sharmila', 'lastname' => 'Llena',
        'employment_status' => 'active', 'is_active' => true, 'pay_type' => 'daily', 'basic_pay' => 475,
    ]);

    $this->seed(CustomWeeklyScheduleSeeder::class);

    // Week 1 (Nov 9-15): Garcia has Duty on Wed Nov 11, Day-off Sun Nov 15, lunch 11:00
    $gWed = ShiftRoster::withoutEntityScope()->where('employee_id', $garcia->id)->whereDate('roster_date', '2026-11-11')->sole();
    $gSun = ShiftRoster::withoutEntityScope()->where('employee_id', $garcia->id)->whereDate('roster_date', '2026-11-15')->sole();
    expect($gWed->duty_tag)->toBe('Duty')->and($gWed->break_start)->toBe('11:00:00')
        ->and($gSun->is_rest_day)->toBeTrue();

    // Week 8 (Dec 28 - Jan 3): Garcia mid-week lunch swap (12:00 on Mon Dec 28, 11:00 on Fri Jan 1)
    $gMonW8 = ShiftRoster::withoutEntityScope()->where('employee_id', $garcia->id)->whereDate('roster_date', '2026-12-28')->sole();
    $gFriW8 = ShiftRoster::withoutEntityScope()->where('employee_id', $garcia->id)->whereDate('roster_date', '2027-01-01')->sole();
    expect($gMonW8->break_start)->toBe('12:00:00')->and($gMonW8->duty_tag)->toBe('Duty')
        ->and($gFriW8->break_start)->toBe('11:00:00')->and($gFriW8->duty_tag)->toBeNull();

    // ALJO: Llena is Duty Mon-Sat and Day-off Sun
    $lMon = ShiftRoster::withoutEntityScope()->where('employee_id', $llena->id)->whereDate('roster_date', '2026-11-09')->sole();
    $lSun = ShiftRoster::withoutEntityScope()->where('employee_id', $llena->id)->whereDate('roster_date', '2026-11-15')->sole();
    expect($lMon->duty_tag)->toBe('Duty')->and($lMon->break_start)->toBe('12:00:00')
        ->and($lSun->is_rest_day)->toBeTrue();

    // Banias has 84 seeded days (12 weeks x 7 days)
    expect(ShiftRoster::withoutEntityScope()->where('employee_id', $banias->id)->count())->toBe(84);
});

test('employees retain their normal schedule and shift when no custom roster exists or after resetting to normal', function () {
    $emp = Employee::create([
        'entity_id' => $this->centro->id,
        'employee_code' => '099',
        'firstname' => 'Normal',
        'lastname' => 'Worker',
        'employment_status' => 'active',
        'is_active' => true,
        'pay_type' => 'daily',
        'basic_pay' => 475,
        'rest_days' => [0], // Sunday
        'break_start' => '11:00:00',
    ]);

    // No custom roster exists for 2027-02-01 (Monday) or 2027-02-07 (Sunday)
    $mon = app(AttendanceCalculator::class)->scheduleFor($emp, '2027-02-01');
    $sun = app(AttendanceCalculator::class)->scheduleFor($emp, '2027-02-07');
    expect($mon->source)->toBe('default')
        ->and($mon->isRestDay)->toBeFalse()
        ->and($mon->breakStart)->toBe('11:00:00')
        ->and($sun->source)->toBe('default')
        ->and($sun->isRestDay)->toBeTrue();

    // Create a custom override on Monday, then toggle back to normal work -> redundant custom row is removed
    $as = fn () => $this->actingAs($this->manager)->withSession(['current_entity_id' => $this->centro->id]);
    $as()->post('/employee-management/roster/quick-toggle', [
        'employee_id' => $emp->id,
        'roster_date' => '2027-02-01',
        'mode' => 'duty',
    ])->assertSessionHasNoErrors();

    expect(ShiftRoster::withoutEntityScope()->where('employee_id', $emp->id)->count())->toBe(1);

    $as()->post('/employee-management/roster/quick-toggle', [
        'employee_id' => $emp->id,
        'roster_date' => '2027-02-01',
        'mode' => 'work',
    ])->assertSessionHasNoErrors();

    expect(ShiftRoster::withoutEntityScope()->where('employee_id', $emp->id)->count())->toBe(0);
    expect(app(AttendanceCalculator::class)->scheduleFor($emp, '2027-02-01')->source)->toBe('default');
});

