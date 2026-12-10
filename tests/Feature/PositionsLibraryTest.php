<?php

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
    $this->entity = Entity::create(['code' => 'POS-BR', 'name' => 'JAM Opticus Corp.', 'is_active' => true]);
    Permission::findOrCreate('libraries.positions.manage', 'web');
    Permission::findOrCreate('libraries.employees.manage', 'web');

    $this->user = User::factory()->create();
    $this->user->assignRole(Role::findOrCreate('HR', 'web')->syncPermissions(['libraries.employees.manage']));
    $this->user->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->as = fn () => $this->actingAs($this->user)->withSession(['current_entity_id' => $this->entity->id]);
});

test('positions library supports listing, creating, updating, and deleting unused positions', function () {
    ($this->as)()->get('/libraries/positions')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('libraries/positions/page')
            ->where('totalPositions', 9));

    ($this->as)()->post('/libraries/positions', [
        'code' => 'POS-010',
        'name' => 'Warehouse Supervisor',
        'department' => 'WAREHOUSE (GT)',
        'description' => 'Leads warehouse inventory and dispatch.',
        'is_active' => true,
    ])->assertSessionHasNoErrors();

    $pos = Position::where('code', 'POS-010')->firstOrFail();
    expect($pos->name)->toBe('Warehouse Supervisor')
        ->and($pos->department)->toBe('WAREHOUSE (GT)')
        ->and($pos->created_by)->toBe($this->user->id)
        ->and($pos->updated_by)->toBe($this->user->id);

    ($this->as)()->get('/libraries/positions?search=POS-010')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('positions.0.updater.id', $this->user->id)
            ->where('positions.0.created_at', fn ($v) => filled($v))
            ->where('positions.0.updated_at', fn ($v) => filled($v)));

    // Duplicate code / name rejected.
    ($this->as)()->post('/libraries/positions', [
        'code' => 'POS-010',
        'name' => 'Warehouse Supervisor',
    ])->assertSessionHasErrors(['code', 'name']);

    // Update position as a different user: updated_by tracks the last user who touched the record.
    $editor = User::factory()->create(['firstname' => 'Editor', 'lastname' => 'User']);
    $editor->assignRole('HR');
    $editor->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->actingAs($editor)->withSession(['current_entity_id' => $this->entity->id])
        ->put("/libraries/positions/{$pos->id}", [
            'code' => 'POS-010',
            'name' => 'Warehouse Lead',
            'department' => 'WAREHOUSE (GT)',
            'is_active' => true,
        ])->assertSessionHasNoErrors();
    expect($pos->fresh()->name)->toBe('Warehouse Lead')
        ->and($pos->fresh()->updated_by)->toBe($editor->id);

    // Employee Directory includes active library positions with their default department.
    ($this->as)()->get('/libraries/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('positions', fn ($positions) => collect($positions)->contains('Warehouse Lead'))
            ->where('positionOptions', fn ($opts) => collect($opts)->contains(fn ($o) => $o['name'] === 'Warehouse Lead' && $o['department'] === 'WAREHOUSE (GT)')));

    // Delete blocked while assigned to an employee.
    $emp = Employee::create([
        'entity_id' => $this->entity->id,
        'employee_code' => '43',
        'firstname' => 'Jeffrey',
        'lastname' => 'Tanieo',
        'position' => 'Warehouse Lead',
        'employment_status' => 'active',
        'pay_type' => 'monthly',
        'basic_pay' => 12389.58,
        'is_active' => true,
    ]);

    // Renaming a position in the library automatically updates assigned employees.
    ($this->as)()->put("/libraries/positions/{$pos->id}", [
        'code' => 'POS-010',
        'name' => 'Warehouse Officer',
        'department' => 'WAREHOUSE (GT)',
        'is_active' => true,
    ])->assertSessionHasNoErrors();
    expect($emp->fresh()->position)->toBe('Warehouse Officer');

    // Deactivating a position hides it from Employee Directory options.
    ($this->as)()->put("/libraries/positions/{$pos->id}", [
        'code' => 'POS-010',
        'name' => 'Warehouse Officer',
        'department' => 'WAREHOUSE (GT)',
        'is_active' => false,
    ])->assertSessionHasNoErrors();
    ($this->as)()->get('/libraries/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('positions', fn ($positions) => ! collect($positions)->contains('Warehouse Officer')));

    ($this->as)()->delete("/libraries/positions/{$pos->id}")->assertSessionHas('error');
    expect(Position::whereKey($pos->id)->exists())->toBeTrue();

    // Unassigned position can be deleted.
    $emp->update(['position' => null]);
    ($this->as)()->delete("/libraries/positions/{$pos->id}")->assertSessionHas('status');
    expect(Position::whereKey($pos->id)->exists())->toBeFalse();
});
