<?php

use App\Enums\RoleEnum;
use App\Models\AttendanceRequest;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Carbon::setTestNow('2026-10-14 08:00:00'); // Wednesday 8:00 AM (1 hour before 9:00 AM shift)
    config(['attendance.geofence_enabled' => false]);

    $this->entity = Entity::create(['code' => 'AR-BRANCH', 'name' => 'Requests Clinic', 'is_active' => true]);

    $this->staff = User::factory()->create();
    $this->staff->assignRole(RoleEnum::Employee->value);
    $this->staff->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->employee = Employee::create([
        'entity_id' => $this->entity->id,
        'user_id' => $this->staff->id,
        'employee_code' => 'EMP-AR',
        'firstname' => 'Mark',
        'lastname' => 'Reyes',
        'employment_status' => 'active',
        'employment_type' => 'regular',
        'pay_type' => 'monthly',
        'basic_pay' => 25000,
        'rest_days' => [0], // Sunday
        'is_active' => true,
    ]);

    $this->as = fn () => $this->actingAs($this->staff)->withSession(['current_entity_id' => $this->entity->id]);
});

afterEach(fn () => Carbon::setTestNow());

test('overtime can be filed across multiple dynamic date ranges including rest days, and past dates are rejected atomically', function () {
    // Sat Oct 17 + Sun Oct 18 (rest day) + Tue Oct 20 = 3 overtime requests
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'overtime',
        'date_ranges' => [
            ['start_date' => '2026-10-17', 'end_date' => '2026-10-18'],
            ['start_date' => '2026-10-20', 'end_date' => '2026-10-20'],
        ],
        'reason' => 'Month-end rush lens edging',
    ])->assertSessionHasNoErrors();

    $dates = AttendanceRequest::query()->withoutEntityScope()->orderBy('work_date')->pluck('work_date')->map->toDateString()->all();
    expect($dates)->toBe(['2026-10-17', '2026-10-18', '2026-10-20']);

    // Past date in second row rejects the entire submission without creating any row.
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'overtime',
        'date_ranges' => [
            ['start_date' => '2026-10-22', 'end_date' => '2026-10-22'],
            ['start_date' => '2026-10-13', 'end_date' => '2026-10-13'],
        ],
        'reason' => 'Includes past date',
    ])->assertSessionHasErrors('date_ranges.1.start_date');

    expect(AttendanceRequest::query()->withoutEntityScope()->count())->toBe(3);
});

test('official business expands across date ranges, skips rest days, and shares the uploaded attachment', function () {
    Storage::fake('local');

    // Sat Oct 17 – Mon Oct 19 (Sun Oct 18 is rest day -> skipped) + Wed Oct 21 = 3 OB days
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'official_business',
        'destination' => 'Cebu Optical Trade Expo',
        'date_ranges' => [
            ['start_date' => '2026-10-17', 'end_date' => '2026-10-19'],
            ['start_date' => '2026-10-21', 'end_date' => '2026-10-21'],
        ],
        'reason' => 'Attending supplier conference and frame sourcing',
        'attachment' => UploadedFile::fake()->create('travel-order.pdf', 120, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $rows = AttendanceRequest::query()->withoutEntityScope()->orderBy('work_date')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('work_date')->map->toDateString()->all())->toBe(['2026-10-17', '2026-10-19', '2026-10-21'])
        ->and($rows->pluck('destination')->unique()->all())->toBe(['Cebu Optical Trade Expo'])
        ->and($rows->pluck('attachment_path')->unique()->filter()->count())->toBe(1);

    // Rest-day-only range is rejected.
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'official_business',
        'destination' => 'Supplier',
        'date_ranges' => [
            ['start_date' => '2026-10-25', 'end_date' => '2026-10-25'], // Sunday
        ],
        'reason' => 'Sunday only',
    ])->assertSessionHasErrors('date_ranges.0.start_date');
});

test('absence notices expand across ranges, skip rest days, compute notice status per day, and reject checked-in days', function () {
    // Filed Wed Oct 14 at 8:00 AM (1 hr before 9:00 AM shift -> Wed is late, Thu is on_time).
    // Also Sat Oct 17 – Mon Oct 19 skips Sun Oct 18 (rest day).
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'absence_notice',
        'date_ranges' => [
            ['start_date' => '2026-10-14', 'end_date' => '2026-10-15'],
            ['start_date' => '2026-10-17', 'end_date' => '2026-10-19'],
        ],
        'reason' => 'Recovering from high fever',
    ])->assertSessionHasNoErrors();

    $rows = AttendanceRequest::query()->withoutEntityScope()->orderBy('work_date')->get();
    expect($rows->pluck('work_date')->map->toDateString()->all())->toBe(['2026-10-14', '2026-10-15', '2026-10-17', '2026-10-19'])
        ->and($rows->pluck('notice_status')->all())->toBe(['late', 'on_time', 'on_time', 'on_time'])
        ->and($rows->pluck('status')->unique()->all())->toBe([AttendanceRequest::STATUS_NOTED]);

    // Existing check-in on any day in a range rejects the entire submission.
    DtrEntry::create([
        'entity_id' => $this->entity->id,
        'employee_id' => $this->employee->id,
        'work_date' => '2026-10-21',
        'time_in' => '09:00:00',
        'attendance_status' => 'present',
        'status' => DtrEntry::STATUS_OPEN,
    ]);

    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'absence_notice',
        'date_ranges' => [
            ['start_date' => '2026-10-20', 'end_date' => '2026-10-22'],
        ],
        'reason' => 'Cannot report to work',
    ])->assertSessionHasErrors('date_ranges.0.start_date');

    expect(AttendanceRequest::query()->withoutEntityScope()->whereDate('work_date', '2026-10-20')->exists())->toBeFalse();
});

test('overlapping rows are rejected and time corrections remain single-day only', function () {
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'overtime',
        'date_ranges' => [
            ['start_date' => '2026-10-15', 'end_date' => '2026-10-17'],
            ['start_date' => '2026-10-17', 'end_date' => '2026-10-18'],
        ],
        'reason' => 'Overlapping OT ranges',
    ])->assertSessionHasErrors('date_ranges.1.start_date');

    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'correction',
        'date_ranges' => [
            ['start_date' => '2026-10-13', 'end_date' => '2026-10-14'],
        ],
        'requested_time_in' => '09:00',
        'reason' => 'Trying multi-day correction',
    ])->assertSessionHasErrors('date_ranges');

    expect(AttendanceRequest::query()->withoutEntityScope()->count())->toBe(0);
});
