<?php

use App\Enums\RoleEnum;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Carbon::setTestNow('2026-10-14 09:00:00'); // Wednesday
    config(['attendance.geofence_enabled' => false, 'people.leave.min_notice_days' => 0]);

    $this->entity = Entity::create(['code' => 'LR-BRANCH', 'name' => 'Leave Clinic', 'is_active' => true]);

    $this->staff = User::factory()->create();
    $this->staff->assignRole(RoleEnum::Employee->value);
    $this->staff->entities()->attach($this->entity->id, ['is_default' => true]);

    $this->employee = Employee::create([
        'entity_id' => $this->entity->id,
        'user_id' => $this->staff->id,
        'employee_code' => 'EMP-1',
        'firstname' => 'Ana',
        'lastname' => 'Cruz',
        'employment_status' => 'active',
        'employment_type' => 'regular',
        'pay_type' => 'monthly',
        'basic_pay' => 25000,
        'rest_days' => [0], // Sunday
        'is_active' => true,
    ]);

    $this->vl = LeaveType::create([
        'code' => 'VL',
        'name' => 'Vacation Leave',
        'is_paid' => true,
        'balance_tracked' => true,
        'annual_entitlement' => 10,
        'allow_half_day' => true,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $this->sil = LeaveType::create([
        'code' => 'SIL',
        'name' => 'Service Incentive Leave',
        'is_paid' => true,
        'balance_tracked' => true,
        'annual_entitlement' => 5,
        'allow_half_day' => false,
        'is_active' => true,
        'sort_order' => 2,
    ]);

    $this->as = fn () => $this->actingAs($this->staff)->withSession(['current_entity_id' => $this->entity->id]);
});

afterEach(fn () => Carbon::setTestNow());

test('employee can file multiple date ranges with per-row whole day, morning, and afternoon durations', function () {
    Storage::fake('local');

    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'leave',
        'leave_type_id' => $this->vl->id,
        'date_ranges' => [
            ['start_date' => '2026-10-19', 'end_date' => '2026-10-20', 'half_day' => ''], // Mon–Tue whole day = 2.0
            ['start_date' => '2026-10-21', 'end_date' => '2026-10-21', 'half_day' => 'am'], // Wed morning = 0.5
            ['start_date' => '2026-10-22', 'end_date' => '2026-10-23', 'half_day' => 'pm'], // Thu–Fri afternoons = 1.0
        ],
        'reason' => 'Family errands and dental checkup',
        'attachment' => UploadedFile::fake()->create('note.pdf', 100, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $requests = LeaveRequest::query()->withoutEntityScope()->orderBy('start_date')->get();
    expect($requests)->toHaveCount(3)
        ->and((float) $requests[0]->days_count)->toBe(2.0)
        ->and($requests[0]->half_day)->toBeNull()
        ->and((float) $requests[1]->days_count)->toBe(0.5)
        ->and($requests[1]->half_day)->toBe('am')
        ->and((float) $requests[2]->days_count)->toBe(1.0)
        ->and($requests[2]->half_day)->toBe('pm')
        ->and($requests->pluck('attachment_path')->unique()->filter()->count())->toBe(1);

    $balance = LeaveBalance::withoutEntityScope()->where('employee_id', $this->employee->id)->where('leave_type_id', $this->vl->id)->sole();
    expect((float) $balance->reserved)->toBe(3.5);
});

test('multi-day half-day range skips rest days when calculating deductible days', function () {
    // Sat Oct 17, Sun Oct 18 (rest day), Mon Oct 19 -> 2 working mornings = 1.0 day
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'leave',
        'leave_type_id' => $this->vl->id,
        'date_ranges' => [
            ['start_date' => '2026-10-17', 'end_date' => '2026-10-19', 'half_day' => 'am'],
        ],
        'reason' => 'Morning therapy sessions',
    ])->assertSessionHasNoErrors();

    $leave = LeaveRequest::query()->withoutEntityScope()->sole();
    expect((float) $leave->days_count)->toBe(1.0)
        ->and($leave->half_day)->toBe('am');
});

test('overlapping rows in the same submission are rejected atomically', function () {
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'leave',
        'leave_type_id' => $this->vl->id,
        'date_ranges' => [
            ['start_date' => '2026-10-19', 'end_date' => '2026-10-21', 'half_day' => ''],
            ['start_date' => '2026-10-21', 'end_date' => '2026-10-22', 'half_day' => 'am'],
        ],
        'reason' => 'Overlapping rows',
    ])->assertSessionHasErrors('date_ranges.1.start_date');

    expect(LeaveRequest::query()->withoutEntityScope()->count())->toBe(0);
});

test('combined days across ranges are checked against balance and half-day allowance atomically', function () {
    // 10 VL credits available; requesting 6 + 5 = 11 days fails without creating any rows.
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'leave',
        'leave_type_id' => $this->vl->id,
        'date_ranges' => [
            ['start_date' => '2026-10-19', 'end_date' => '2026-10-24', 'half_day' => ''], // 6 days
            ['start_date' => '2026-10-26', 'end_date' => '2026-10-30', 'half_day' => ''], // 5 days
        ],
        'reason' => 'Too many days',
    ])->assertSessionHasErrors('leave_type_id');

    expect(LeaveRequest::query()->withoutEntityScope()->count())->toBe(0);

    // Leave type that disallows half-day rejects half_day on any row.
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'leave',
        'leave_type_id' => $this->sil->id,
        'date_ranges' => [
            ['start_date' => '2026-10-19', 'end_date' => '2026-10-19', 'half_day' => 'pm'],
        ],
        'reason' => 'Half-day SIL not allowed',
    ])->assertSessionHasErrors('date_ranges.0.half_day');

    expect(LeaveRequest::query()->withoutEntityScope()->count())->toBe(0);
});

test('contiguous rows cannot bypass the long-leave notice policy', function () {
    config([
        'people.leave.min_notice_days' => 7,
        'people.leave.long_leave_days' => 7,
        'people.leave.long_leave_notice_days' => 28,
    ]);

    // Today is Oct 14; Oct 22 is 8 days ahead (satisfies 7-day notice, fails 28-day long-leave notice).
    // Splitting Oct 22–29 (8 consecutive days) across two contiguous rows still triggers 28-day notice.
    ($this->as)()->post('/employee-management/requests', [
        'kind' => 'leave',
        'leave_type_id' => $this->vl->id,
        'date_ranges' => [
            ['start_date' => '2026-10-22', 'end_date' => '2026-10-26', 'half_day' => ''],
            ['start_date' => '2026-10-27', 'end_date' => '2026-10-29', 'half_day' => 'am'],
        ],
        'reason' => 'Long trip split across rows',
    ])->assertSessionHasErrors('date_ranges.0.start_date');

    expect(LeaveRequest::query()->withoutEntityScope()->count())->toBe(0);
});
