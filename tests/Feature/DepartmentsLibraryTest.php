<?php

use App\Models\Department;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->entity = Entity::create(['code' => 'DEPT-BR', 'name' => 'JAM Opticus Corp.', 'is_active' => true]);
    Permission::findOrCreate('libraries.departments.manage', 'web');
    Permission::findOrCreate('libraries.employees.manage', 'web');

    $this->user = User::factory()->create(['firstname' => 'Admin', 'lastname' => 'User']);
    $this->user->assignRole(Role::findOrCreate('HR', 'web')->syncPermissions(['libraries.employees.manage']));
    $this->user->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->as = fn () => $this->actingAs($this->user)->withSession(['current_entity_id' => $this->entity->id]);
});

test('departments library supports CRUD, updated_by tracking, active-only options, and rename sync', function () {
    ($this->as)()->get('/libraries/departments')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('libraries/departments/page')
            ->where('totalDepartments', 3));

    ($this->as)()->post('/libraries/departments', [
        'code' => 'DEPT-004',
        'name' => 'FINANCE',
        'description' => 'Accounting and treasury.',
        'is_active' => true,
    ])->assertSessionHasNoErrors();

    $dept = Department::where('code', 'DEPT-004')->firstOrFail();
    expect($dept->name)->toBe('FINANCE')
        ->and($dept->updated_by)->toBe($this->user->id);

    // Appears in Employee Directory & Positions Library options.
    ($this->as)()->get('/libraries/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('departments', fn ($depts) => collect($depts)->contains('FINANCE')));
    ($this->as)()->get('/libraries/positions')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('departments', fn ($depts) => collect($depts)->contains('FINANCE')));

    // Assign to an employee & a position, then rename: both sync automatically.
    $emp = Employee::create([
        'entity_id' => $this->entity->id,
        'employee_code' => '99',
        'firstname' => 'Ana',
        'lastname' => 'Reyes',
        'department' => 'FINANCE',
        'employment_status' => 'active',
        'pay_type' => 'monthly',
        'basic_pay' => 15000,
        'is_active' => true,
    ]);
    $pos = Position::create([
        'code' => 'POS-099',
        'name' => 'Treasury Clerk',
        'department' => 'FINANCE',
        'is_active' => true,
    ]);

    ($this->as)()->put("/libraries/departments/{$dept->id}", [
        'code' => 'DEPT-004',
        'name' => 'FINANCE & ACCOUNTING',
        'is_active' => true,
    ])->assertSessionHasNoErrors();

    expect($emp->fresh()->department)->toBe('FINANCE & ACCOUNTING')
        ->and($pos->fresh()->department)->toBe('FINANCE & ACCOUNTING');

    // Delete blocked while assigned.
    ($this->as)()->delete("/libraries/departments/{$dept->id}")->assertSessionHas('error');
    expect(Department::whereKey($dept->id)->exists())->toBeTrue();

    // Deactivating hides it from Employee Directory and Positions Library options.
    ($this->as)()->put("/libraries/departments/{$dept->id}", [
        'code' => 'DEPT-004',
        'name' => 'FINANCE & ACCOUNTING',
        'is_active' => false,
    ])->assertSessionHasNoErrors();
    ($this->as)()->get('/libraries/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('departments', fn ($depts) => ! collect($depts)->contains('FINANCE & ACCOUNTING')));
    ($this->as)()->get('/libraries/positions')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('departments', fn ($depts) => ! collect($depts)->contains('FINANCE & ACCOUNTING')));

    // Unassigned department can be deleted.
    $emp->update(['department' => null]);
    $pos->update(['department' => null]);
    ($this->as)()->delete("/libraries/departments/{$dept->id}")->assertSessionHas('status');
    expect(Department::whereKey($dept->id)->exists())->toBeFalse();
});
