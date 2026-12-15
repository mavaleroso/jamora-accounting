<?php

namespace App\Services\People;

use App\Models\AttendanceRequest;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\ShiftRoster;
use App\Models\ShiftTemplate;
use App\Support\RichText;
use App\Support\SystemSettings;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for timekeeping computations (web punches, manual entries,
 * CSV imports, corrections and the daily close).
 *
 * Rules (PH Labor Code / DOLE + company policy in config/people.php):
 *  - Schedule = published roster > employee's own shift > the company's default shift (shift library, else config).
 *  - Tardiness counts from scheduled start once the grace period is exceeded.
 *  - Undertime = minutes left before scheduled end.
 *  - Regular hours are capped at the scheduled net hours and 8 hours (Art. 83).
 *  - OT rendered = work after regular hours end (scheduled end; the 8th hour on rest days and holidays),
 *    starting after the unpaid break before OT and stopping at the OT ceiling (System Settings), with a
 *    min threshold and floored to blocks. Payable OT (ot_hours_approved) = all OT rendered on a day that
 *    has an approved overtime request. The request authorises overtime; the time clock decides how many hours.
 *  - Night differential = hours worked between 22:00 and 06:00 (Art. 86), less unpaid breaks and time past
 *    the OT ceiling.
 *  - Day type combines rest day and holiday for premium computation.
 */
class AttendanceCalculator
{
    public const WORKED_STATUSES = ['present', 'late', 'undertime'];

    public function __construct(protected SystemSettings $settings) {}

    /**
     * Resolve the effective schedule for an employee on a date.
     */
    public function scheduleFor(Employee $employee, CarbonInterface|string $date): WorkSchedule
    {
        $date = $date instanceof CarbonInterface ? $date->copy() : Carbon::parse($date);
        $dateStr = $date->toDateString();

        $roster = ShiftRoster::query()
            ->withoutEntityScope()
            ->where('employee_id', $employee->id)
            ->whereDate('roster_date', $dateStr)
            ->where('status', ShiftRoster::STATUS_PUBLISHED)
            ->first();

        if ($roster) {
            return $this->withPresetBreak($employee, new WorkSchedule(
                $roster->id,
                (string) $roster->shift_name,
                $roster->is_rest_day ? null : $this->normalizeTime($roster->shift_start),
                $roster->is_rest_day ? null : $this->normalizeTime($roster->shift_end),
                (int) ($roster->break_minutes ?? 60),
                (int) ($roster->grace_minutes ?? 5),
                (bool) $roster->is_rest_day,
                'roster',
            ), $roster->break_start);
        }

        $isRestDay = in_array($date->dayOfWeek, $employee->restDayNumbers(), true);
        $template = $employee->default_shift_template_id
            ? $employee->defaultShiftTemplate()->withoutEntityScope()->first()
            : null;

        if ($template) {
            return $this->withPresetBreak($employee, new WorkSchedule(
                null,
                $isRestDay ? 'Rest Day' : $template->name,
                $isRestDay ? null : $this->normalizeTime($template->start_time),
                $isRestDay ? null : $this->normalizeTime($template->end_time),
                (int) $template->break_minutes,
                (int) $template->grace_minutes,
                $isRestDay,
                'template',
            ));
        }

        // The company's default shift in its shift library (else the configured one).
        $default = ShiftTemplate::defaultShift($employee->entity_id);

        return $this->withPresetBreak($employee, new WorkSchedule(
            null,
            $isRestDay ? 'Rest Day' : $default['name'],
            $isRestDay ? null : $this->normalizeTime($default['start']),
            $isRestDay ? null : $this->normalizeTime($default['end']),
            $default['break_minutes'],
            $default['grace_minutes'],
            $isRestDay,
            'default',
        ));
    }

    /**
     * The schedule with the effective preset break (roster override, else the employee's preset — exactly an hour),
     * when the day's shift has a break and the preset fits within it.
     */
    protected function withPresetBreak(Employee $employee, WorkSchedule $schedule, ?string $overrideBreakStart = null): WorkSchedule
    {
        $breakStart = $overrideBreakStart ?? $employee->break_start;
        $window = $schedule->isRestDay || $schedule->breakMinutes <= 0
            ? null
            : WorkSchedule::fitBreak($breakStart, $schedule->start, $schedule->end, WorkSchedule::presetBreakMinutes());

        return $window === null ? $schedule : new WorkSchedule(
            $schedule->rosterId,
            $schedule->shiftName,
            $schedule->start,
            $schedule->end,
            $schedule->breakMinutes,
            $schedule->graceMinutes,
            $schedule->isRestDay,
            $schedule->source,
            ...$window,
        );
    }

    public function holidayFor(?int $entityId, CarbonInterface|string $date): ?Holiday
    {
        $dateStr = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();

        return Holiday::query()
            ->applicableTo($entityId)
            ->whereDate('holiday_date', $dateStr)
            ->orderByDesc('entity_id')
            ->first();
    }

    public function dayType(bool $isRestDay, ?Holiday $holiday): string
    {
        $base = match ($holiday?->type) {
            Holiday::TYPE_REGULAR => 'regular_holiday',
            Holiday::TYPE_SPECIAL => 'special_holiday',
            default => null,
        };

        if ($base !== null) {
            return $isRestDay ? $base.'_rest_day' : $base;
        }

        return $isRestDay ? 'rest_day' : 'regular';
    }

    /**
     * Throw a validation error when a DTR can no longer be changed.
     */
    public function assertEditable(?DtrEntry $dtr, string $field = 'dtr'): void
    {
        if ($dtr && $dtr->isLocked()) {
            throw ValidationException::withMessages([
                $field => 'This time record is locked because payroll for its cut-off has already been computed.',
            ]);
        }
    }

    /**
     * Recompute every derived field of a DTR from its punches and schedule. Does not save.
     */
    public function compute(DtrEntry $dtr, ?Employee $employee = null): DtrEntry
    {
        $employee ??= Employee::query()->withoutEntityScope()->findOrFail($dtr->employee_id);
        $date = Carbon::parse($dtr->work_date)->startOfDay();
        $dateStr = $date->toDateString();

        $schedule = $this->scheduleFor($employee, $date);
        $holiday = $this->holidayFor($dtr->entity_id ?? $employee->entity_id, $date);
        $dayType = $this->dayType($schedule->isRestDay, $holiday);
        $isWorkingDay = $dayType === 'regular';

        $dtr->shift_roster_id = $schedule->rosterId;
        $dtr->scheduled_in = $schedule->start;
        $dtr->scheduled_out = $schedule->end;
        $dtr->day_type = $dayType;

        $hasIn = filled($dtr->time_in);
        $hasOut = filled($dtr->time_out);
        $hasBreak = filled($dtr->break_out) || filled($dtr->break_in);

        // Approved leave with no work rendered
        if ($dtr->leave_request_id && ! $hasIn && ! $hasOut && ! $hasBreak) {
            return $this->zeroOut($dtr, 'on_leave', false);
        }

        if (! $hasIn && ! $hasOut) {
            if ($hasBreak) {
                return $this->zeroOut($dtr, 'incomplete', false);
            }
            if (! $isWorkingDay) {
                return $this->zeroOut($dtr, $holiday ? 'holiday' : 'rest_day', false);
            }

            return $this->zeroOut($dtr, 'absent', true);
        }

        $tardiness = 0;
        $undertime = 0;
        $regularMinutes = 0;
        $otMinutes = 0;
        $ndMinutes = 0;

        $schedIn = $schedule->start ? Carbon::parse($dateStr.' '.$schedule->start) : null;
        $schedOut = $schedule->end ? Carbon::parse($dateStr.' '.$schedule->end) : null;
        if ($schedIn && $schedOut && $schedOut->lte($schedIn)) {
            $schedOut->addDay();
        }

        // Half-day leave: only the other half of the shift is expected, so lateness and undertime
        // are measured against that half (AM leave -> afternoon, PM leave -> morning).
        $scheduledBreak = $schedule->breakMinutes;
        $halfDay = $dtr->leave_request_id
            ? LeaveRequest::query()->withoutEntityScope()->whereKey($dtr->leave_request_id)->value('half_day')
            : null;
        if ($halfDay && $isWorkingDay && $schedIn && $schedOut) {
            $halfNet = intdiv(max(0, (int) $schedIn->diffInMinutes($schedOut) - $scheduledBreak), 2);
            if ($halfDay === 'am') {
                $schedIn = $schedOut->copy()->subMinutes($halfNet);
            } else {
                $schedOut = $schedIn->copy()->addMinutes($halfNet);
            }
            $scheduledBreak = 0;
            $dtr->scheduled_in = $schedIn->format('H:i:s');
            $dtr->scheduled_out = $schedOut->format('H:i:s');
        }

        if ($hasIn && ! $hasOut) {
            if (! $schedule->isRestDay && $schedIn) {
                $in = Carbon::parse($dateStr.' '.$this->normalizeTime($dtr->time_in));
                $tardiness = $this->lateMinutes($in, $schedIn, $schedule->graceMinutes);
            }

            $dtr->fill([
                'tardiness_minutes' => $tardiness,
                'undertime_minutes' => 0,
                'regular_hours' => 0,
                'ot_hours' => 0,
                'night_diff_hours' => 0,
                'over_break_minutes' => 0,
                'attendance_status' => 'incomplete',
                'is_absent' => false,
            ]);

            return $dtr;
        }

        if (! $hasIn && $hasOut) {
            return $this->zeroOut($dtr, 'incomplete', false);
        }

        $in = Carbon::parse($dateStr.' '.$this->normalizeTime($dtr->time_in));
        $out = Carbon::parse($dateStr.' '.$this->normalizeTime($dtr->time_out));
        if ($out->lte($in)) {
            $out->addDay(); // overnight shift
        }

        $spanMinutes = $in->diffInMinutes($out);
        [$breakMinutes, $breakStart, $breakEnd] = $this->breakWindow($dtr, $dateStr, $in, $spanMinutes, $scheduledBreak);
        // A punched break longer than the allotted one (Employee Handbook, over-break). Only counted, never deducted here.
        $overBreak = $breakStart && $scheduledBreak > 0 ? max(0, $breakMinutes - $scheduledBreak) : 0;
        $workedMinutes = max(0, $spanMinutes - $breakMinutes);
        $regularCap = (int) config('people.timekeeping.regular_hours_per_day', 8) * 60;
        // When regular hours end, so overtime can follow; null when the day has none to follow.
        $regularEnd = null;

        if (! $schedule->isRestDay && $schedIn && $schedOut) {
            $tardiness = $this->lateMinutes($in, $schedIn, $schedule->graceMinutes);
            $undertime = $out->lt($schedOut) ? (int) $out->diffInMinutes($schedOut) : 0;
            $scheduledNet = max(0, $schedIn->diffInMinutes($schedOut) - $scheduledBreak);
            $netFromSchedule = $scheduledNet > 0 ? max(0, $scheduledNet - $tardiness - $undertime) : $regularCap;
            $regularMinutes = min($workedMinutes, $netFromSchedule, $regularCap);
            $regularEnd = $schedOut;
        } else {
            // Rest day / holiday work: first 8 hours at day premium, excess is OT.
            $regularMinutes = min($workedMinutes, $regularCap);
            if ($workedMinutes > $regularCap) {
                // The 8th hour ends this long after check-in, the unpaid meal break included.
                $regularEnd = $in->copy()->addMinutes($regularCap + $breakMinutes);
            }
        }

        $unpaid = $breakStart && $breakEnd ? [[$breakStart, $breakEnd]] : [];
        $workEnd = $out;
        if ($regularEnd) {
            [$otStart, $otEnd] = $this->otWindow($regularEnd, $in, $out);
            $otMinutes = $otEnd->gt($otStart) ? (int) $otStart->diffInMinutes($otEnd) : 0;
            // The break before OT is unpaid and nothing past the ceiling counts, night differential included.
            $unpaid[] = [$regularEnd, $otStart];
            $workEnd = $otEnd;
        }

        $otMinutes = $this->applyOtPolicy($otMinutes);
        $ndMinutes = $this->nightDiffMinutes($in, $workEnd, $unpaid);

        $status = 'present';
        if ($tardiness > 0) {
            $status = 'late';
        } elseif ($undertime > 0) {
            $status = 'undertime';
        }

        $dtr->fill([
            'tardiness_minutes' => $tardiness,
            'undertime_minutes' => $undertime,
            'regular_hours' => round($regularMinutes / 60, 2),
            'ot_hours' => round($otMinutes / 60, 2),
            'night_diff_hours' => round($ndMinutes / 60, 2),
            'over_break_minutes' => $overBreak,
            'attendance_status' => $status,
            'is_absent' => false,
        ]);

        $this->syncApprovedOt($dtr);

        return $dtr;
    }

    /**
     * Payable OT is the OT actually rendered, but only on a day with an approved overtime request and a written
     * accomplishment (the output report the Employee Handbook asks for with the overtime slip). Called on every
     * recompute so no other path (manual edit, import, approval) can grant OT.
     */
    public function syncApprovedOt(DtrEntry $dtr): DtrEntry
    {
        $dtr->ot_hours_approved = $this->otHeldForReport($dtr) || ! $this->hasApprovedOt($dtr->employee_id, $dtr->work_date) ? 0 : (float) $dtr->ot_hours;

        return $dtr;
    }

    /** Whether the day's rendered OT waits for its accomplishment (output report) before it is payable. */
    public function otHeldForReport(DtrEntry $dtr): bool
    {
        return (float) $dtr->ot_hours > 0 && RichText::isBlank($dtr->accomplishment);
    }

    /**
     * Approved official business stretches the day to cover the time away (missing punches are filled,
     * an earlier start or later end replaces the punch). Recomputes; does not save.
     */
    public function applyOfficialBusiness(?DtrEntry $dtr, Employee $employee, AttendanceRequest $ob): DtrEntry
    {
        $dtr ??= new DtrEntry([
            'entity_id' => $ob->entity_id,
            'employee_id' => $employee->id,
            'work_date' => $ob->work_date->toDateString(),
        ]);

        // Whole-day official business credits the scheduled shift. Requests filed before that change
        // carry their own window, which still applies.
        $schedule = $this->scheduleFor($employee, $ob->work_date);
        $obIn = $this->normalizeTime($ob->requested_time_in) ?? $schedule->start;
        $obOut = $this->normalizeTime($ob->requested_time_out) ?? $schedule->end;
        $in = $this->normalizeTime($dtr->time_in);
        $out = $this->normalizeTime($dtr->time_out);

        if ($obIn && (! $in || $obIn < $in)) {
            $dtr->time_in = $obIn;
        }
        if ($obOut && (! $out || $obOut > $out)) {
            $dtr->time_out = $obOut;
        }

        $dtr->source = $dtr->source ?: 'official_business';
        $dtr->notes = trim(($dtr->notes ?? '')." [Official business: {$ob->destination}]");

        return $this->compute($dtr, $employee);
    }

    /**
     * Yesterday's record when it is a shift still running past midnight (checked in, not out, and
     * within the longest plausible shift). Breaks and the check-out after midnight belong to it.
     */
    public function openOvernightShift(int $employeeId, CarbonInterface $at): ?DtrEntry
    {
        $yesterday = $at->copy()->subDay()->toDateString();

        $dtr = DtrEntry::query()
            ->withoutEntityScope()
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $yesterday)
            ->whereNotNull('time_in')
            ->whereNull('time_out')
            ->first();

        if (! $dtr) {
            return null;
        }

        $timeIn = $this->normalizeTime($dtr->time_in);
        $isOvernight = ($dtr->scheduled_in && $dtr->scheduled_out && $dtr->scheduled_out <= $dtr->scheduled_in)
            || ($timeIn !== null && $timeIn >= '20:00:00');
        if (! $isOvernight || $at->format('H:i:s') >= '08:00:00') {
            return null;
        }

        $started = Carbon::parse($yesterday.' '.$timeIn);
        $maxHours = (int) config('people.timekeeping.max_shift_hours', 18);

        return $started->diffInMinutes($at) <= $maxHours * 60 ? $dtr : null;
    }

    public function approvedOfficialBusiness(int $employeeId, CarbonInterface|string $date): ?AttendanceRequest
    {
        $dateStr = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();

        return AttendanceRequest::query()
            ->withoutEntityScope()
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $dateStr)
            ->where('request_type', AttendanceRequest::TYPE_OFFICIAL_BUSINESS)
            ->where('status', 'approved')
            ->first();
    }

    public function hasApprovedOt(int $employeeId, CarbonInterface|string $date): bool
    {
        $dateStr = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();

        return AttendanceRequest::query()
            ->withoutEntityScope()
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $dateStr)
            ->where('request_type', AttendanceRequest::TYPE_OVERTIME)
            ->where('status', 'approved')
            ->exists();
    }

    /**
     * End-of-day close: create DTR rows for rostered employees who did not report.
     *  - working day, no punch, no approved leave  -> absent (no work, no pay)
     *  - regular holiday (unworked)                 -> holiday (paid per Art. 94)
     *  - approved leave                             -> on_leave
     *  - approved official business                -> credited the whole scheduled day, even if punched
     *  - rest day / special non-working day         -> no row (no work, no pay; not an absence)
     *
     * @return array{absent:int, holiday:int, on_leave:int, official_business:int, skipped:int}
     */
    public function closeDay(int $entityId, CarbonInterface|string $date): array
    {
        $date = $date instanceof CarbonInterface ? $date->copy()->startOfDay() : Carbon::parse($date)->startOfDay();
        $dateStr = $date->toDateString();
        $result = ['absent' => 0, 'holiday' => 0, 'on_leave' => 0, 'official_business' => 0, 'skipped' => 0];

        $employees = Employee::query()
            ->withoutEntityScope()
            ->where('entity_id', $entityId)
            ->where('is_active', true)
            ->where('is_timekeeping_exempt', false)
            ->where('employment_status', 'active')
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $dateStr))
            ->where(fn ($q) => $q->whereNull('separation_date')->orWhereDate('separation_date', '>', $dateStr))
            ->get();

        $holiday = $this->holidayFor($entityId, $date);

        foreach ($employees as $employee) {
            $dtr = DtrEntry::query()
                ->withoutEntityScope()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $dateStr)
                ->first();

            if ($dtr && ($dtr->isLocked() || $dtr->leave_request_id)) {
                $result['skipped']++;

                continue;
            }

            // Approved official business: the employee worked off-site all day. Any punches made anyway
            // (e.g. checking in before leaving) only widen the day, so an unfinished record is completed.
            if ($ob = $this->approvedOfficialBusiness($employee->id, $dateStr)) {
                $this->applyOfficialBusiness($dtr, $employee, $ob)->save();
                $result['official_business']++;

                continue;
            }

            if ($dtr && (filled($dtr->time_in) || filled($dtr->time_out) || filled($dtr->break_out) || filled($dtr->break_in))) {
                $result['skipped']++;

                continue;
            }

            $leave = LeaveRequest::query()
                ->withoutEntityScope()
                ->where('employee_id', $employee->id)
                ->where('status', LeaveRequest::STATUS_APPROVED)
                ->whereDate('start_date', '<=', $dateStr)
                ->whereDate('end_date', '>=', $dateStr)
                ->first();

            $schedule = $this->scheduleFor($employee, $date);
            $dayType = $this->dayType($schedule->isRestDay, $holiday);

            if ($leave) {
                $status = 'on_leave';
            } elseif ($dayType === 'regular') {
                $status = 'absent';
            } elseif (str_starts_with($dayType, 'regular_holiday')) {
                $status = 'holiday';
            } else {
                $result['skipped']++;

                continue;
            }

            $dtr ??= new DtrEntry([
                'entity_id' => $entityId,
                'employee_id' => $employee->id,
                'work_date' => $dateStr,
            ]);

            $dtr->fill([
                'shift_roster_id' => $schedule->rosterId,
                'scheduled_in' => $schedule->start,
                'scheduled_out' => $schedule->end,
                'day_type' => $dayType,
                'leave_request_id' => $leave?->id,
                'source' => $dtr->source ?: 'system',
                'status' => $dtr->status ?: DtrEntry::STATUS_OPEN,
            ]);
            $this->zeroOut($dtr, $status, $status === 'absent');
            if ($status === 'absent') {
                $dtr->notes = trim(($dtr->notes ?? '').' [Auto: no punch on scheduled work day]');
            }
            $dtr->save();

            $result[$status]++;
        }

        return $result;
    }

    protected function zeroOut(DtrEntry $dtr, string $status, bool $absent): DtrEntry
    {
        $dtr->fill([
            'regular_hours' => 0,
            'ot_hours' => 0,
            'ot_hours_approved' => 0,
            'tardiness_minutes' => 0,
            'undertime_minutes' => 0,
            'night_diff_hours' => 0,
            'over_break_minutes' => 0,
            'attendance_status' => $status,
            'is_absent' => $absent,
        ]);

        return $dtr;
    }

    protected function lateMinutes(Carbon $in, Carbon $schedIn, int $grace): int
    {
        if ($in->lte($schedIn)) {
            return 0;
        }

        $late = (int) $schedIn->diffInMinutes($in);

        return $late > $grace ? $late : 0;
    }

    /**
     * @return array{0:int,1:?Carbon,2:?Carbon} [break minutes, actual break start, actual break end]
     */
    protected function breakWindow(DtrEntry $dtr, string $dateStr, Carbon $in, int $spanMinutes, int $scheduledBreak): array
    {
        if (filled($dtr->break_out) && filled($dtr->break_in)) {
            $bo = Carbon::parse($dateStr.' '.$this->normalizeTime($dtr->break_out));
            if ($bo->lt($in)) {
                $bo->addDay();
            }
            $bi = Carbon::parse($dateStr.' '.$this->normalizeTime($dtr->break_in));
            if ($bi->lte($bo)) {
                $bi->addDay();
            }

            return [(int) $bo->diffInMinutes($bi), $bo, $bi];
        }

        $threshold = (int) config('people.timekeeping.auto_break_after_minutes', 300);

        return [$spanMinutes > $threshold ? $scheduledBreak : 0, null, null];
    }

    protected function applyOtPolicy(int $otMinutes): int
    {
        $minimum = (int) config('people.timekeeping.ot_minimum_minutes', 0);
        $block = max(1, (int) config('people.timekeeping.ot_block_minutes', 1));

        if ($otMinutes < $minimum) {
            return 0;
        }

        return intdiv($otMinutes, $block) * $block;
    }

    /**
     * When overtime can be counted once regular hours end: after the unpaid break before overtime, and up
     * to the ceiling (the first time that time of day comes round after regular hours end), within the punches.
     * Both are set in System Settings.
     *
     * @return array{0:Carbon,1:Carbon} [start, end]; no overtime when end is not after start
     */
    protected function otWindow(Carbon $regularEnd, Carbon $in, Carbon $out): array
    {
        $start = $regularEnd->copy()->addMinutes($this->settings->overtimeBreakMinutes());
        if ($in->gt($start)) {
            $start = $in->copy();
        }

        $end = $out->copy();
        if ($ceiling = $this->settings->overtimeCeiling()) {
            $cap = Carbon::parse($regularEnd->toDateString().' '.$ceiling);
            if ($cap->lte($regularEnd)) {
                $cap->addDay();
            }
            if ($cap->lt($end)) {
                $end = $cap;
            }
        }

        return [$start, $end];
    }

    /**
     * Recompute every time record payroll has not locked yet (of the given employees, else everyone's), so the
     * cut-off in progress follows a policy or shift just changed. Saves only the records whose figures change.
     *
     * @param  list<int>|null  $employeeIds
     * @return int records changed
     */
    public function recomputeUnlocked(?array $employeeIds = null): int
    {
        $changed = 0;
        if ($employeeIds === []) {
            return 0;
        }

        DtrEntry::query()
            ->withoutEntityScope()
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', DtrEntry::STATUS_LOCKED))
            ->whereNotNull('time_in')
            ->whereNotNull('time_out')
            ->with(['employee' => fn ($q) => $q->withoutEntityScope()])
            ->lazyById(200)
            ->each(function (DtrEntry $dtr) use (&$changed) {
                if (! $dtr->employee) {
                    return;
                }

                $this->compute($dtr, $dtr->employee);
                if ($dtr->isDirty()) {
                    $dtr->save();
                    $changed++;
                }
            });

        return $changed;
    }

    /**
     * @param  list<array{0:Carbon,1:Carbon}>  $unpaid  breaks within the day that are not worked time
     */
    protected function nightDiffMinutes(Carbon $in, Carbon $out, array $unpaid = []): int
    {
        $ndStart = (string) config('people.timekeeping.night_diff_start', '22:00');
        $ndEnd = (string) config('people.timekeeping.night_diff_end', '06:00');

        // Only the part of a break between check-in and the end of counted work was counted as worked.
        $unpaid = array_filter(array_map(
            fn (array $gap) => [$gap[0]->gt($in) ? $gap[0] : $in, $gap[1]->lt($out) ? $gap[1] : $out],
            $unpaid,
        ), fn (array $gap) => $gap[1]->gt($gap[0]));

        $total = 0;
        $cursor = $in->copy()->subDay()->startOfDay();
        $last = $out->copy()->startOfDay();

        while ($cursor->lte($last)) {
            $wStart = Carbon::parse($cursor->toDateString().' '.$ndStart);
            $wEnd = Carbon::parse($cursor->toDateString().' '.$ndEnd);
            if ($wEnd->lte($wStart)) {
                $wEnd->addDay();
            }

            $total += $this->overlap($in, $out, $wStart, $wEnd);
            foreach ($unpaid as [$from, $to]) {
                $total -= $this->overlap($from, $to, $wStart, $wEnd);
            }

            $cursor->addDay();
        }

        return max(0, $total);
    }

    protected function overlap(Carbon $aStart, Carbon $aEnd, Carbon $bStart, Carbon $bEnd): int
    {
        $start = $aStart->gt($bStart) ? $aStart : $bStart;
        $end = $aEnd->lt($bEnd) ? $aEnd : $bEnd;

        return $end->gt($start) ? (int) $start->diffInMinutes($end) : 0;
    }

    public function normalizeTime(?string $time): ?string
    {
        if (blank($time)) {
            return null;
        }

        return Carbon::parse($time)->format('H:i:s');
    }
}
