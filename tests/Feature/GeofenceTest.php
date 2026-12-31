<?php

use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-10-14 09:00:00');
    foreach (['attendance.view', 'attendance.punch'] as $p) {
        Permission::findOrCreate($p, 'web');
    }

    // The branch itself has the geofence switched on (as every seeded branch does).
    $this->entity = Entity::create(['code' => 'GEO', 'name' => 'Geo Clinic', 'is_active' => true,
        'latitude' => 14.5547, 'longitude' => 121.0244, 'geofence_radius' => 250, 'geofence_enforced' => true]);

    $this->staff = User::factory()->create();
    $this->staff->assignRole(Role::findOrCreate('Employee', 'web')->syncPermissions(['attendance.view', 'attendance.punch']));
    $this->staff->entities()->attach($this->entity->id, ['is_default' => true]);
    $this->employee = Employee::create(['entity_id' => $this->entity->id, 'user_id' => $this->staff->id, 'employee_code' => 'G-1', 'firstname' => 'Gina',
        'lastname' => 'Test', 'employment_status' => 'active', 'pay_type' => 'monthly', 'basic_pay' => 20000, 'rest_days' => ['sun']]);

    $this->punch = fn (array $coords = []) => $this->actingAs($this->staff)->withSession(['current_entity_id' => $this->entity->id])
        ->post('/employee-management/attendance/punch', ['employee_id' => $this->employee->id, 'punch_type' => 'check_in', ...$coords]);
});

afterEach(fn () => Carbon::setTestNow());

test('with geofencing off system-wide, employees clock in anywhere even if the branch enforces it', function () {
    config(['attendance.geofence_enabled' => false]);

    ($this->punch)()->assertSessionHasNoErrors();
    expect(DtrEntry::where('employee_id', $this->employee->id)->value('time_in'))->toBe('09:00:00');

    // The clock screen shows the same rule, and the settings dialog keeps the branch's own choice.
    $this->actingAs($this->staff)->withSession(['current_entity_id' => $this->entity->id])->get('/employee-management/attendance')
        ->assertInertia(fn (Assert $page) => $page
            ->where('branchLocation.geofence_enforced', false)
            ->where('branchLocation.branch_geofence_enforced', true)
            ->where('branchLocation.geofence_system_enabled', false));
});

test('with geofencing on, the branch setting applies: location is required and must be within the radius', function () {
    config(['attendance.geofence_enabled' => true]);

    ($this->punch)()->assertSessionHasErrors('location');
    ($this->punch)(['latitude' => 10.3157, 'longitude' => 123.8854])->assertSessionHasErrors('location');   // Cebu, far away
    expect(DtrEntry::count())->toBe(0);

    ($this->punch)(['latitude' => 14.5548, 'longitude' => 121.0245])->assertSessionHasNoErrors();         // about 15m away
    expect(DtrEntry::where('employee_id', $this->employee->id)->value('location_status'))->toBe('verified');
});

test('with geofencing on but switched off for the branch, nobody is blocked', function () {
    config(['attendance.geofence_enabled' => true]);
    $this->entity->update(['geofence_enforced' => false]);

    ($this->punch)()->assertSessionHasNoErrors();
});

test('a timekeeper can configure the geofence for every accessible company, and each company enforces its own geofence', function () {
    config(['attendance.geofence_enabled' => true]);
    Permission::findOrCreate('attendance.manage', 'web');

    $otherEntity = Entity::create([
        'code' => 'JAM_OPTICUS',
        'name' => 'JAM Opticus',
        'is_active' => true,
        'latitude' => 8.9475,
        'longitude' => 125.5406,
        'geofence_radius' => 150,
        'geofence_enforced' => true,
    ]);

    $hr = User::factory()->create();
    $hr->givePermissionTo(['attendance.view', 'attendance.manage']);
    $hr->entities()->attach([$this->entity->id => ['is_default' => true], $otherEntity->id => ['is_default' => false]]);

    // Timekeeper sees geofence configurations for both companies
    $this->actingAs($hr)->withSession(['current_entity_id' => $this->entity->id])
        ->get('/employee-management/attendance')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('branchLocations', 2)
            ->where('branchLocations', fn ($locations) => collect($locations)->pluck('id')->sort()->values()->all() === [$this->entity->id, $otherEntity->id]));

    // Timekeeper updates JAM Opticus's geofence while Geo Clinic is the current branch
    $this->actingAs($hr)->withSession(['current_entity_id' => $this->entity->id])
        ->post('/employee-management/attendance/geofence', [
            'entity_id' => $otherEntity->id,
            'latitude' => 8.9500,
            'longitude' => 125.5450,
            'geofence_radius' => 300,
            'geofence_enforced' => false,
        ])
        ->assertSessionHasNoErrors();

    $otherEntity->refresh();
    expect((float) $otherEntity->latitude)->toBe(8.95)
        ->and((float) $otherEntity->longitude)->toBe(125.545)
        ->and($otherEntity->geofence_radius)->toBe(300)
        ->and($otherEntity->geofence_enforced)->toBeFalse()
        ->and($this->entity->fresh()->geofence_enforced)->toBeTrue();
});

test('clinic staff can punch at the other clinic without switching companies', function (string $home, string $other) {
    config(['attendance.geofence_enabled' => true]);
    $this->entity->update(['code' => $home]);
    Entity::create([
        'code' => $other, 'name' => 'Other clinic', 'is_active' => true,
        'latitude' => 8.9475, 'longitude' => 125.5406, 'geofence_radius' => 100, 'geofence_enforced' => false,
    ]);

    $this->actingAs($this->staff)->withSession(['current_entity_id' => $this->entity->id])
        ->get('/employee-management/attendance')
        ->assertInertia(fn (Assert $page) => $page
            ->where('branchLocation.geofence_enforced', true)
            ->where('branchLocation.alternate.name', 'Other clinic')
            ->where('branchLocation.alternate.geofence_radius', 100)
            ->has('branchLocations', 1));

    ($this->punch)()->assertSessionHasErrors('location');
    // About 167 m away, outside the other clinic's smaller perimeter.
    ($this->punch)(['latitude' => 8.9490, 'longitude' => 125.5406])->assertSessionHasErrors('location');

    $coords = ['latitude' => 8.9475, 'longitude' => 125.5406];
    ($this->punch)($coords)->assertSessionHasNoErrors();
    Carbon::setTestNow('2026-10-14 17:00:00');
    ($this->punch)([...$coords, 'punch_type' => 'check_out', 'accomplishment' => 'Served patients.', 'notes' => 'No break recorded.'])
        ->assertSessionHasNoErrors();

    $entry = DtrEntry::withoutEntityScope()->sole();
    expect($entry->entity_id)->toBe($this->entity->id)
        ->and($entry->employee_id)->toBe($this->employee->id)
        ->and($entry->time_in)->toBe('09:00:00')
        ->and($entry->time_out)->toBe('17:00:00')
        ->and($entry->location_status)->toBe('verified')
        ->and((float) $entry->distance_meters)->toBe(0.0);
})->with([['A_JAMORA', 'AL_JAMORA'], ['AL_JAMORA', 'A_JAMORA']]);

test('a wider partner perimeter counts even when home is closer, but wholesale locations do not', function () {
    config(['attendance.geofence_enabled' => true]);
    $this->entity->update(['code' => 'A_JAMORA', 'geofence_radius' => 50]);
    Entity::create(['code' => 'AL_JAMORA', 'name' => 'Partner clinic', 'is_active' => true,
        'latitude' => 14.5577, 'longitude' => 121.0244, 'geofence_radius' => 250]);
    Entity::create(['code' => 'JAM_OPTICUS', 'name' => 'Wholesale', 'is_active' => true,
        'latitude' => 8.9475, 'longitude' => 125.5406, 'geofence_radius' => 250]);

    ($this->punch)(['latitude' => 8.9475, 'longitude' => 125.5406])->assertSessionHasErrors('location');
    ($this->punch)(['latitude' => 14.5557, 'longitude' => 121.0244])->assertSessionHasNoErrors();
    expect((float) DtrEntry::sole()->distance_meters)->toBeGreaterThan(220)->toBeLessThan(225);
});
