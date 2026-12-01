<?php

use App\Enums\RoleEnum;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\ShiftRoster;
use App\Models\ShiftTemplate;
use App\Models\User;
use Carbon\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Carbon::setTestNow('2026-10-14 09:00:00'); // Wednesday

    $this->aj = Entity::create(['code' => 'A_JAMORA', 'name' => 'A. Jamora Optical', 'is_active' => true]);
    $this->jam = Entity::create(['code' => 'JAM_OPTICUS', 'name' => 'JAM Opticus', 'is_active' => true]);

    ShiftTemplate::ensureDefault($this->aj->id);
    ShiftTemplate::ensureDefault($this->jam->id);

    $this->owner = User::factory()->create();
    $this->owner->assignRole(RoleEnum::Admin->value);
    $this->owner->entities()->attach($this->aj->id, ['is_default' => true]);

    $this->ajEmp = Employee::create([
        'entity_id' => $this->aj->id,
        'employee_code' => 'AJ-1',
        'firstname' => 'Ana',
        'lastname' => 'Cruz',
        'employment_status' => 'active',
        'employment_type' => 'regular',
        'pay_type' => 'monthly',
        'basic_pay' => 25000,
        'rest_days' => [0],
        'is_active' => true,
    ]);

    $this->jamEmp = Employee::create([
        'entity_id' => $this->jam->id,
        'employee_code' => 'JAM-1',
        'firstname' => 'Ben',
        'lastname' => 'Diaz',
        'employment_status' => 'active',
        'employment_type' => 'regular',
        'pay_type' => 'monthly',
        'basic_pay' => 25000,
        'rest_days' => [0],
        'is_active' => true,
    ]);

    $this->as = fn () => $this->actingAs($this->owner)->withSession(['current_entity_id' => $this->aj->id]);
});

afterEach(fn () => Carbon::setTestNow());

test('roster lists employees across all accessible companies with their company label and allows managing shifts for each', function () {
    ($this->as)()->get('/employee-management/roster?week_start=2026-10-12')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('employee-management/roster/page')
            ->has('companies', 2)
            ->has('rosterMatrix', 2)
            ->where('rosterMatrix.0.employee.entity.name', 'A. Jamora Optical')
            ->where('rosterMatrix.1.employee.entity.name', 'JAM Opticus'));

    // Assign a draft shift to an employee belonging to another company in the directory.
    ($this->as)()->post('/employee-management/roster', [
        'employee_id' => $this->jamEmp->id,
        'roster_date' => '2026-10-16',
        'shift_name' => 'Mid Shift',
        'shift_start' => '10:00',
        'shift_end' => '19:00',
        'status' => 'draft',
    ])->assertSessionHasNoErrors();

    $jamRoster = ShiftRoster::query()->withoutEntityScope()->where('employee_id', $this->jamEmp->id)->sole();
    expect($jamRoster->entity_id)->toBe($this->jam->id)
        ->and($jamRoster->status)->toBe(ShiftRoster::STATUS_DRAFT);

    // Publishing scoped to A. Jamora Optical leaves JAM Opticus draft untouched; publishing all publishes it.
    ($this->as)()->post('/employee-management/roster/publish', [
        'week_start' => '2026-10-12',
        'company_id' => $this->aj->id,
    ])->assertSessionHasNoErrors();
    expect($jamRoster->fresh()->status)->toBe(ShiftRoster::STATUS_DRAFT);

    ($this->as)()->post('/employee-management/roster/publish', [
        'week_start' => '2026-10-12',
    ])->assertSessionHasNoErrors();
    expect($jamRoster->fresh()->status)->toBe(ShiftRoster::STATUS_PUBLISHED);

    // Deleting a roster entry belonging to another accessible company works cleanly.
    ($this->as)()->delete("/employee-management/roster/{$jamRoster->id}")->assertSessionHasNoErrors();
    expect(ShiftRoster::query()->withoutEntityScope()->whereKey($jamRoster->id)->exists())->toBeFalse();
});
