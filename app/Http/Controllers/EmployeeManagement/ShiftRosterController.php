<?php

namespace App\Http\Controllers\EmployeeManagement;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRequest;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\ShiftRoster;
use App\Models\ShiftTemplate;
use App\Services\People\AttendanceCalculator;
use App\Services\People\EmployeeResolver;
use App\Support\EntityContext;
use App\Support\ViewMode;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ShiftRosterController extends Controller
{
    public function __construct(
        protected AttendanceCalculator $attendanceCalculator,
        protected EmployeeResolver $employeeResolver
    ) {}

    public function index(Request $request, EntityContext $entityContext): Response
    {
        $entityId = $entityContext->id();
        $weekStartInput = $request->get('week_start');

        $startOfWeek = $weekStartInput
            ? Carbon::parse($weekStartInput)->startOfWeek()
            : Carbon::now()->startOfWeek();

        $endOfWeek = (clone $startOfWeek)->endOfWeek();

        // Staff who neither schedule nor pay the team only ever see their own week, as does an Admin in the employee view.
        if (! $request->user()->canAny(['roster.manage', 'payroll.view', 'payroll.manage']) || app(ViewMode::class)->asEmployee($request->user())) {
            return $this->mySchedule($request, $entityId, $startOfWeek, $endOfWeek);
        }

        $companies = $request->user()
            ? $request->user()->directoryEntities()->orderBy('name')->get(['entities.id', 'entities.code', 'entities.name'])
            : collect();
        $companyIds = $companies->pluck('id')->all() ?: array_filter([(int) $entityId]);

        // 7 days of the week with holiday metadata
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $currentDay = (clone $startOfWeek)->addDays($i);
            $holiday = $this->attendanceCalculator->holidayFor($entityId, $currentDay);
            $days[] = [
                'date' => $currentDay->toDateString(),
                'dayName' => $currentDay->format('D'),
                'fullDate' => $currentDay->format('M d, Y'),
                'isToday' => $currentDay->isToday(),
                'holiday' => $holiday ? [
                    'name' => $holiday->name,
                    'type' => $holiday->type,
                ] : null,
            ];
        }

        $employees = Employee::query()
            ->withoutEntityScope()
            ->whereIn('entity_id', $companyIds)
            ->where('is_active', true)
            ->with([
                'entity:id,code,name',
                'defaultShiftTemplate' => fn ($q) => $q->withoutGlobalScope('entity'),
            ])
            ->orderBy('lastname')
            ->orderBy('firstname')
            ->get(['id', 'entity_id', 'employee_code', 'firstname', 'lastname', 'position', 'default_shift_template_id', 'rest_days', 'break_start']);

        // Active shift libraries per company (and the current company's for quick reference).
        $allTemplates = ShiftTemplate::query()
            ->withoutGlobalScope('entity')
            ->whereIn('entity_id', $companyIds)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('start_time')
            ->orderBy('name')
            ->get(['id', 'entity_id', 'code', 'name', 'start_time', 'end_time', 'break_minutes', 'grace_minutes', 'color', 'is_default']);

        $shiftTemplatesByCompany = collect($companyIds)
            ->mapWithKeys(fn (int $cid) => [$cid => $allTemplates->where('entity_id', $cid)->values()])
            ->all();
        $defaultShiftsByCompany = collect($companyIds)
            ->mapWithKeys(fn (int $cid) => [$cid => ShiftTemplate::defaultShift($cid)])
            ->all();

        $shiftTemplates = $shiftTemplatesByCompany[$entityId] ?? collect();
        $defaultShift = $defaultShiftsByCompany[$entityId] ?? ShiftTemplate::defaultShift($entityId);

        $rosters = ShiftRoster::query()
            ->withoutEntityScope()
            ->whereIn('entity_id', $companyIds)
            ->whereBetween('roster_date', [$startOfWeek->toDateString(), $endOfWeek->toDateString()])
            ->with(['template' => fn ($q) => $q->withoutGlobalScope('entity')])
            ->get();

        // Active approved leaves in this period to warn managers of conflicts
        $leaves = LeaveRequest::query()
            ->withoutEntityScope()
            ->whereIn('entity_id', $companyIds)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->where(function ($q) use ($startOfWeek, $endOfWeek) {
                $q->whereBetween('start_date', [$startOfWeek->toDateString(), $endOfWeek->toDateString()])
                    ->orWhereBetween('end_date', [$startOfWeek->toDateString(), $endOfWeek->toDateString()])
                    ->orWhere(function ($sub) use ($startOfWeek, $endOfWeek) {
                        $sub->where('start_date', '<=', $startOfWeek->toDateString())
                            ->where('end_date', '>=', $endOfWeek->toDateString());
                    });
            })
            ->with('type')
            ->get();

        $rosterMatrix = [];
        $totalShifts = 0;
        $publishedCount = 0;
        $draftCount = 0;

        foreach ($employees as $employee) {
            $empShifts = [];
            $restDays = $employee->restDayNumbers();
            $companyDefault = $defaultShiftsByCompany[$employee->entity_id] ?? $defaultShift;

            foreach ($days as $day) {
                $dateStr = $day['date'];
                $shift = $rosters->first(function ($r) use ($employee, $dateStr) {
                    return $r->employee_id === $employee->id && $r->roster_date->toDateString() === $dateStr;
                });

                // Check leave conflict
                $leaveConflict = $leaves->first(function ($l) use ($employee, $dateStr) {
                    return $l->employee_id === $employee->id
                        && $l->start_date <= $dateStr
                        && $l->end_date >= $dateStr;
                });

                $isEmployeeRestDay = in_array(Carbon::parse($dateStr)->dayOfWeek, $restDays, true);

                if ($shift) {
                    $totalShifts++;
                    if ($shift->status === ShiftRoster::STATUS_PUBLISHED) {
                        $publishedCount++;
                    } else {
                        $draftCount++;
                    }

                    $empShifts[$dateStr] = [
                        'id' => $shift->id,
                        'is_custom' => true,
                        'shift_template_id' => $shift->shift_template_id,
                        'shift_name' => $shift->shift_name,
                        'shift_start' => $shift->shift_start,
                        'shift_end' => $shift->shift_end,
                        'break_minutes' => $shift->break_minutes,
                        'break_start' => $shift->break_start,
                        'grace_minutes' => $shift->grace_minutes,
                        'is_rest_day' => (bool) $shift->is_rest_day,
                        'duty_tag' => $shift->duty_tag,
                        'status' => $shift->status,
                        'notes' => $shift->notes,
                        'leave_conflict' => $leaveConflict ? [
                            'type' => $leaveConflict->type?->name ?? 'Leave',
                            'reason' => $leaveConflict->reason,
                        ] : null,
                    ];
                } else {
                    $defaultTpl = $employee->defaultShiftTemplate;
                    $default = $companyDefault;
                    $empShifts[$dateStr] = [
                        'id' => null,
                        'is_custom' => false,
                        'shift_template_id' => $defaultTpl?->id ?? $default['id'],
                        'shift_name' => $isEmployeeRestDay ? 'Rest Day' : ($defaultTpl?->name ?? $default['name']),
                        'shift_start' => $isEmployeeRestDay ? null : ($defaultTpl?->start_time ?? $default['start']),
                        'shift_end' => $isEmployeeRestDay ? null : ($defaultTpl?->end_time ?? $default['end']),
                        'break_minutes' => $defaultTpl?->break_minutes ?? $default['break_minutes'],
                        'break_start' => null,
                        'grace_minutes' => $defaultTpl?->grace_minutes ?? $default['grace_minutes'],
                        'is_rest_day' => $isEmployeeRestDay,
                        'duty_tag' => null,
                        'status' => 'normal',
                        'notes' => null,
                        'leave_conflict' => $leaveConflict ? [
                            'type' => $leaveConflict->type?->name ?? 'Leave',
                            'reason' => $leaveConflict->reason,
                        ] : null,
                    ];
                }
            }

            $weeklyBreaks = collect($empShifts)
                ->filter(fn (array $s) => ! $s['is_rest_day'])
                ->map(fn (array $s) => $s['break_start'] ?: $employee->break_start)
                ->filter()
                ->map(fn (string $t) => substr($t, 0, 5))
                ->unique()
                ->values()
                ->all();

            $rosterMatrix[] = [
                'employee' => [
                    'id' => $employee->id,
                    'entity_id' => $employee->entity_id,
                    'entity' => $employee->entity ? $employee->entity->only(['id', 'code', 'name']) : null,
                    'schedule_group' => $employee->entity?->code === 'AL_JAMORA' ? 'ALJO' : 'CENTRO',
                    'code' => $employee->employee_code,
                    'firstname' => $employee->firstname,
                    'lastname' => $employee->lastname,
                    'name' => $employee->name,
                    'position' => $employee->position,
                    'break_start' => $employee->break_start ? substr((string) $employee->break_start, 0, 5) : null,
                    'weekly_breaks' => $weeklyBreaks,
                ],
                'shifts' => $empShifts,
            ];
        }

        return Inertia::render('employee-management/roster/page', [
            'days' => $days,
            'weekStart' => $startOfWeek->toDateString(),
            'weekEnd' => $endOfWeek->toDateString(),
            'employees' => $employees,
            'companies' => $companies->map(fn (Entity $c) => $c->only(['id', 'code', 'name']))->values()->all(),
            'shiftTemplates' => $shiftTemplates,
            'shiftTemplatesByCompany' => $shiftTemplatesByCompany,
            // The shift everyone works unless rostered otherwise: the company default in the shift library.
            'defaultShift' => $defaultShift,
            'defaultShiftsByCompany' => $defaultShiftsByCompany,
            'canManageShifts' => $this->employeeResolver->may($request->user(), 'libraries.shifts.manage', 'roster.manage'),
            'canManageRoster' => $this->employeeResolver->may($request->user(), 'roster.manage'),
            'rosterMatrix' => $rosterMatrix,
            'summary' => [
                'totalShifts' => $totalShifts,
                'publishedCount' => $publishedCount,
                'draftCount' => $draftCount,
            ],
        ]);
    }

    /**
     * "My Schedule": one employee's week as the time clock will see it (published roster > shift
     * template > company default) with their holidays, approved leave and official business. Draft
     * shifts and colleagues' schedules or leave are never sent.
     */
    private function mySchedule(Request $request, int $entityId, Carbon $startOfWeek, Carbon $endOfWeek): Response
    {
        $user = $request->user();
        $today = Carbon::today();
        $employee = $this->employeeResolver->forUser($user, $entityId);

        $shared = [
            'weekStart' => $startOfWeek->toDateString(),
            'weekEnd' => $endOfWeek->toDateString(),
            'today' => $today->toDateString(),
            'can' => [
                'fileLeave' => $user->can('leave.file'),
                'fileAttendance' => $user->canAny(['attendance.view', 'attendance.punch']),
            ],
        ];

        if (! $employee) {
            return Inertia::render('employee-management/roster/my-schedule', [...$shared, 'employee' => null]);
        }

        $from = $startOfWeek->toDateString();
        $to = $endOfWeek->toDateString();

        $rosters = ShiftRoster::query()
            ->where('employee_id', $employee->id)
            ->where('status', ShiftRoster::STATUS_PUBLISHED)
            ->whereBetween('roster_date', [$from, $to])
            ->get(['id', 'roster_date', 'duty_tag', 'notes', 'published_at'])
            ->keyBy(fn (ShiftRoster $r) => $r->roster_date->toDateString());

        $leaves = LeaveRequest::query()
            ->with('type:id,code,name')
            ->where('employee_id', $employee->id)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $to)
            ->whereDate('end_date', '>=', $from)
            ->get();

        $business = AttendanceRequest::query()
            ->where('employee_id', $employee->id)
            ->where('request_type', AttendanceRequest::TYPE_OFFICIAL_BUSINESS)
            ->where('status', 'approved')
            ->whereBetween('work_date', [$from, $to])
            ->get()
            ->keyBy(fn (AttendanceRequest $a) => $a->work_date->toDateString());

        // A shift counts as "updated" when it was (re)published within the last week.
        $recentSince = $today->copy()->subDays(7);

        $days = collect(CarbonPeriod::create($startOfWeek, $endOfWeek))->map(function (Carbon $date) use ($employee, $rosters, $leaves, $business, $recentSince, $today) {
            $d = $date->toDateString();
            $schedule = $this->attendanceCalculator->scheduleFor($employee, $date);
            $holiday = $this->attendanceCalculator->holidayFor($employee->entity_id, $date);
            $leave = $leaves->first(fn (LeaveRequest $l) => $l->start_date->toDateString() <= $d && $l->end_date->toDateString() >= $d);
            $ob = $business->get($d);
            $roster = $rosters->get($d);

            $minutes = 0;
            if (! $schedule->isRestDay && $schedule->start && $schedule->end) {
                $start = Carbon::parse("{$d} {$schedule->start}");
                $end = Carbon::parse("{$d} {$schedule->end}");
                if ($end->lte($start)) {
                    $end->addDay(); // overnight shift
                }
                $minutes = max(0, (int) $start->diffInMinutes($end) - $schedule->breakMinutes);
            }
            if ($leave) {
                $minutes = $leave->half_day ? intdiv($minutes, 2) : 0;
            }

            return [
                'date' => $d,
                'is_today' => $date->isSameDay($today),
                'is_past' => $date->lt($today),
                'shift_name' => $schedule->shiftName,
                'start' => $schedule->start,
                'end' => $schedule->end,
                'break_minutes' => $schedule->isRestDay ? 0 : $schedule->breakMinutes,
                'break_start' => $schedule->breakStart,
                'break_end' => $schedule->breakEnd,
                'grace_minutes' => $schedule->isRestDay ? 0 : $schedule->graceMinutes,
                'is_rest_day' => $schedule->isRestDay,
                'duty_tag' => $schedule->isRestDay ? null : $roster?->duty_tag,
                'source' => $schedule->source,
                'scheduled_minutes' => $minutes,
                'notes' => $roster?->notes,
                'updated_at' => $roster?->published_at?->toIso8601String(),
                'recently_updated' => (bool) $roster?->published_at?->gte($recentSince),
                'holiday' => $holiday ? ['name' => $holiday->name, 'type' => $holiday->type] : null,
                'leave' => $leave ? ['title' => $leave->type?->name ?? 'Leave', 'half_day' => (bool) $leave->half_day] : null,
                'official_business' => $ob ? ['destination' => $ob->destination, 'from' => $ob->requested_time_in, 'to' => $ob->requested_time_out] : null,
            ];
        })->values();

        $workDays = $days->filter(fn (array $day) => $day['scheduled_minutes'] > 0)->count();

        return Inertia::render('employee-management/roster/my-schedule', [
            ...$shared,
            'employee' => $employee->only(['id', 'employee_code', 'name', 'position']),
            'days' => $days->all(),
            'summary' => [
                'scheduledMinutes' => $days->sum('scheduled_minutes'),
                'workDays' => $workDays,
                'restDays' => $days->where('is_rest_day', true)->whereNull('leave')->count(),
                'leaveDays' => $days->sum(fn (array $day) => $day['leave'] ? ($day['leave']['half_day'] ? 0.5 : 1) : 0),
                'holidays' => $days->whereNotNull('holiday')->count(),
            ],
            'lastUpdated' => $rosters->max('published_at')?->toIso8601String(),
            'recentlyUpdated' => $days->contains('recently_updated', true),
        ]);
    }

    public function store(Request $request, EntityContext $entityContext): RedirectResponse
    {
        $companyIds = $this->allowedCompanyIds($request, $entityContext);

        if ($request->has('date') && ! $request->has('roster_date')) {
            $request->merge(['roster_date' => $request->input('date')]);
        }

        $targetEmployee = $request->filled('employee_id')
            ? Employee::query()->withoutEntityScope()->whereIn('entity_id', $companyIds)->find($request->integer('employee_id'))
            : null;
        $targetEntityId = $targetEmployee?->entity_id ?? $entityContext->id();

        $template = ! empty($request->input('shift_template_id'))
            ? ShiftTemplate::query()->withoutGlobalScope('entity')->where('is_active', true)->where(function ($q) use ($targetEntityId) {
                $q->where('entity_id', $targetEntityId)->orWhereNull('entity_id');
            })->find($request->input('shift_template_id'))
            : null;

        if ($template && ! $request->filled('shift_name')) {
            $request->merge(['shift_name' => $template->name]);
        }

        $validated = $request->validate([
            'employee_id' => ['required', Rule::exists('employees', 'id')->whereIn('entity_id', $companyIds)],
            'roster_date' => ['required', 'date'],
            'shift_template_id' => ['nullable', Rule::exists('shift_templates', 'id')->where('is_active', true)],
            'shift_name' => ['required', 'string', 'max:100'],
            'shift_start' => ['nullable', 'date_format:H:i,H:i:s'],
            'shift_end' => ['nullable', 'date_format:H:i,H:i:s'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'break_start' => ['nullable', 'date_format:H:i,H:i:s'],
            'grace_minutes' => ['nullable', 'integer', 'min:0', 'max:60'],
            'is_rest_day' => ['boolean'],
            'duty_tag' => ['nullable', 'string', 'max:60'],
            'status' => ['nullable', 'in:draft,published'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $this->assertDayOpen((int) $validated['employee_id'], $validated['roster_date']);

        $isRestDay = (bool) ($validated['is_rest_day'] ?? false);
        $status = $validated['status'] ?? ShiftRoster::STATUS_PUBLISHED;

        $default = ShiftTemplate::defaultShift($targetEntityId);
        $startTime = $isRestDay ? null : ($validated['shift_start'] ?? $template?->start_time ?? $default['start']);
        $endTime = $isRestDay ? null : ($validated['shift_end'] ?? $template?->end_time ?? $default['end']);
        $breakMin = $isRestDay ? 0 : ($validated['break_minutes'] ?? $template?->break_minutes ?? $default['break_minutes']);
        $breakStart = $isRestDay || blank($validated['break_start'] ?? null)
            ? null
            : Carbon::parse($validated['break_start'])->format('H:i:s');
        $graceMin = $isRestDay ? 0 : ($validated['grace_minutes'] ?? $template?->grace_minutes ?? $default['grace_minutes']);
        $dutyTag = $isRestDay || blank($validated['duty_tag'] ?? null)
            ? null
            : trim((string) $validated['duty_tag']);

        ShiftRoster::withoutEntityScope()->updateOrCreate(
            [
                'employee_id' => $validated['employee_id'],
                'roster_date' => $validated['roster_date'],
            ],
            [
                'entity_id' => $targetEntityId,
                'shift_template_id' => $template?->id,
                'shift_name' => $isRestDay ? 'Rest Day' : $validated['shift_name'],
                'shift_start' => $startTime ? Carbon::parse($startTime)->format('H:i:s') : null,
                'shift_end' => $endTime ? Carbon::parse($endTime)->format('H:i:s') : null,
                'break_minutes' => $breakMin,
                'break_start' => $breakStart,
                'grace_minutes' => $graceMin,
                'is_rest_day' => $isRestDay,
                'duty_tag' => $dutyTag,
                'status' => $status,
                'published_at' => $status === ShiftRoster::STATUS_PUBLISHED ? now() : null,
                'published_by' => $status === ShiftRoster::STATUS_PUBLISHED ? $request->user()?->id : null,
                'notes' => $validated['notes'] ?? null,
            ]
        );
        $this->recomputeDays((int) $validated['employee_id'], $validated['roster_date'], $validated['roster_date'], [$targetEntityId]);

        return redirect()->back()->with('status', 'Shift updated successfully.');
    }

    /**
     * Quick one-click cell toggle between Work, Special Duty (highlighted), and Day-Off.
     */
    public function quickToggle(Request $request, EntityContext $entityContext): RedirectResponse
    {
        $companyIds = $this->allowedCompanyIds($request, $entityContext);

        $validated = $request->validate([
            'employee_id' => ['required', Rule::exists('employees', 'id')->whereIn('entity_id', $companyIds)],
            'roster_date' => ['required', 'date'],
            'mode' => ['required', Rule::in(['work', 'duty', 'rest'])],
            'duty_tag' => ['nullable', 'string', 'max:60'],
        ]);

        $employee = Employee::query()
            ->withoutEntityScope()
            ->whereIn('entity_id', $companyIds)
            ->with(['defaultShiftTemplate' => fn ($q) => $q->withoutGlobalScope('entity')])
            ->findOrFail((int) $validated['employee_id']);

        $dateStr = Carbon::parse($validated['roster_date'])->toDateString();
        $this->assertDayOpen($employee->id, $dateStr);

        $existing = ShiftRoster::query()
            ->withoutEntityScope()
            ->where('employee_id', $employee->id)
            ->whereDate('roster_date', $dateStr)
            ->first();

        $default = ShiftTemplate::defaultShift($employee->entity_id);
        $defaultTpl = $employee->defaultShiftTemplate;
        $isRestDay = $validated['mode'] === 'rest';
        $dutyTag = $validated['mode'] === 'duty'
            ? (trim((string) ($validated['duty_tag'] ?? '')) ?: 'Duty')
            : null;

        // If toggling back to a plain working day that matches the employee's normal schedule,
        // remove any custom override so the day retains their normal shift and rest-day rules.
        $isNormallyRest = in_array(Carbon::parse($dateStr)->dayOfWeek, $employee->restDayNumbers(), true);
        if (
            ! $isRestDay
            && $dutyTag === null
            && ! $isNormallyRest
            && $existing
            && blank($existing->break_start)
            && blank($existing->notes)
            && ($existing->is_rest_day || $this->matchesNormalShift($existing, $defaultTpl, $default))
        ) {
            $existing->delete();
            $this->recomputeDays($employee->id, $dateStr, $dateStr, [$employee->entity_id]);

            return redirect()->back();
        }

        $templateId = $isRestDay ? null : ($existing?->shift_template_id ?? $defaultTpl?->id ?? $default['id']);
        $shiftName = $isRestDay
            ? 'Rest Day'
            : (($existing && ! $existing->is_rest_day && $existing->shift_name) ? $existing->shift_name : ($defaultTpl?->name ?? $default['name']));
        $shiftStart = $isRestDay
            ? null
            : (($existing && ! $existing->is_rest_day && $existing->shift_start) ? $existing->shift_start : ($defaultTpl?->start_time ?? $default['start']));
        $shiftEnd = $isRestDay
            ? null
            : (($existing && ! $existing->is_rest_day && $existing->shift_end) ? $existing->shift_end : ($defaultTpl?->end_time ?? $default['end']));
        $breakMinutes = $isRestDay
            ? 0
            : (($existing && ! $existing->is_rest_day && $existing->break_minutes !== null) ? $existing->break_minutes : ($defaultTpl?->break_minutes ?? $default['break_minutes']));
        $graceMinutes = $isRestDay
            ? 0
            : (($existing && ! $existing->is_rest_day && $existing->grace_minutes !== null) ? $existing->grace_minutes : ($defaultTpl?->grace_minutes ?? $default['grace_minutes']));

        ShiftRoster::withoutEntityScope()->updateOrCreate(
            [
                'employee_id' => $employee->id,
                'roster_date' => $dateStr,
            ],
            [
                'entity_id' => $employee->entity_id,
                'shift_template_id' => $templateId,
                'shift_name' => $shiftName,
                'shift_start' => $shiftStart ? Carbon::parse($shiftStart)->format('H:i:s') : null,
                'shift_end' => $shiftEnd ? Carbon::parse($shiftEnd)->format('H:i:s') : null,
                'break_minutes' => $breakMinutes,
                'break_start' => $isRestDay ? null : $existing?->break_start,
                'grace_minutes' => $graceMinutes,
                'is_rest_day' => $isRestDay,
                'duty_tag' => $dutyTag,
                'status' => ShiftRoster::STATUS_PUBLISHED,
                'published_at' => now(),
                'published_by' => $request->user()?->id,
                'notes' => $existing?->notes,
            ]
        );

        $this->recomputeDays($employee->id, $dateStr, $dateStr, [$employee->entity_id]);

        return redirect()->back();
    }

    /**
     * Set or clear an employee's lunch break override across every open working day in the week.
     */
    public function setWeeklyBreak(Request $request, EntityContext $entityContext): RedirectResponse
    {
        $companyIds = $this->allowedCompanyIds($request, $entityContext);

        $validated = $request->validate([
            'employee_id' => ['required', Rule::exists('employees', 'id')->whereIn('entity_id', $companyIds)],
            'week_start' => ['required', 'date'],
            'break_start' => ['nullable', 'date_format:H:i,H:i:s'],
        ]);

        $employee = Employee::query()
            ->withoutEntityScope()
            ->whereIn('entity_id', $companyIds)
            ->with(['defaultShiftTemplate' => fn ($q) => $q->withoutGlobalScope('entity')])
            ->findOrFail((int) $validated['employee_id']);

        $startOfWeek = Carbon::parse($validated['week_start'])->startOfWeek();
        $endOfWeek = (clone $startOfWeek)->endOfWeek();
        $breakStart = blank($validated['break_start'] ?? null)
            ? null
            : Carbon::parse($validated['break_start'])->format('H:i:s');

        $lockedDates = DtrEntry::query()
            ->withoutEntityScope()
            ->where('employee_id', $employee->id)
            ->whereBetween('work_date', [$startOfWeek->toDateString(), $endOfWeek->toDateString()])
            ->where('status', DtrEntry::STATUS_LOCKED)
            ->pluck('work_date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->all();

        $existingByDate = ShiftRoster::query()
            ->withoutEntityScope()
            ->where('employee_id', $employee->id)
            ->whereBetween('roster_date', [$startOfWeek->toDateString(), $endOfWeek->toDateString()])
            ->get()
            ->keyBy(fn (ShiftRoster $r) => $r->roster_date->toDateString());

        $restDays = $employee->restDayNumbers();
        $default = ShiftTemplate::defaultShift($employee->entity_id);
        $defaultTpl = $employee->defaultShiftTemplate;

        for ($i = 0; $i < 7; $i++) {
            $day = (clone $startOfWeek)->addDays($i);
            $dateStr = $day->toDateString();
            if (in_array($dateStr, $lockedDates, true)) {
                continue;
            }

            $existing = $existingByDate->get($dateStr);
            if ($existing) {
                $newBreak = $existing->is_rest_day ? null : $breakStart;
                $isNormallyRest = in_array($day->dayOfWeek, $restDays, true);
                if (
                    $newBreak === null
                    && $existing->is_rest_day === $isNormallyRest
                    && blank($existing->duty_tag)
                    && blank($existing->notes)
                    && ($existing->is_rest_day || $this->matchesNormalShift($existing, $defaultTpl, $default))
                ) {
                    $existing->delete();
                } else {
                    $existing->update(['break_start' => $newBreak]);
                }

                continue;
            }

            if ($breakStart === null) {
                continue;
            }

            $isRestDay = in_array($day->dayOfWeek, $restDays, true);
            if ($isRestDay) {
                continue;
            }

            ShiftRoster::withoutEntityScope()->create([
                'entity_id' => $employee->entity_id,
                'employee_id' => $employee->id,
                'roster_date' => $dateStr,
                'shift_template_id' => $defaultTpl?->id ?? $default['id'],
                'shift_name' => $defaultTpl?->name ?? $default['name'],
                'shift_start' => Carbon::parse($defaultTpl?->start_time ?? $default['start'])->format('H:i:s'),
                'shift_end' => Carbon::parse($defaultTpl?->end_time ?? $default['end'])->format('H:i:s'),
                'break_minutes' => $defaultTpl?->break_minutes ?? $default['break_minutes'],
                'break_start' => $breakStart,
                'grace_minutes' => $defaultTpl?->grace_minutes ?? $default['grace_minutes'],
                'is_rest_day' => false,
                'duty_tag' => null,
                'status' => ShiftRoster::STATUS_PUBLISHED,
                'published_at' => now(),
                'published_by' => $request->user()?->id,
            ]);
        }

        $this->recomputeDays($employee->id, $startOfWeek->toDateString(), $endOfWeek->toDateString(), [$employee->entity_id]);

        return redirect()->back()->with('status', 'Weekly lunch break updated.');
    }

    public function publish(Request $request, EntityContext $entityContext): RedirectResponse
    {
        $companyIds = $this->allowedCompanyIds($request, $entityContext);
        $requestedCompany = $request->integer('company_id') ?: null;
        $targetIds = $requestedCompany && in_array($requestedCompany, $companyIds, true) ? [$requestedCompany] : $companyIds;

        $weekStart = $request->get('week_start', Carbon::now()->startOfWeek()->toDateString());
        $endOfWeek = Carbon::parse($weekStart)->endOfWeek()->toDateString();

        ShiftRoster::query()
            ->withoutEntityScope()
            ->whereIn('entity_id', $targetIds)
            ->whereBetween('roster_date', [$weekStart, $endOfWeek])
            ->update([
                'status' => ShiftRoster::STATUS_PUBLISHED,
                'published_at' => now(),
                'published_by' => $request->user()?->id,
            ]);
        $this->recomputeDays(null, $weekStart, $endOfWeek, $targetIds);

        return redirect()->back()->with('status', 'Roster for this week has been published.');
    }

    public function destroy(Request $request, ShiftRoster $roster, EntityContext $entityContext): RedirectResponse
    {
        $companyIds = $this->allowedCompanyIds($request, $entityContext);
        if (! in_array($roster->entity_id, $companyIds, true)) {
            abort(403);
        }

        $this->assertDayOpen($roster->employee_id, $roster->roster_date->toDateString());
        $rosterEntityId = $roster->entity_id;
        $roster->delete();
        $this->recomputeDays($roster->employee_id, $roster->roster_date->toDateString(), $roster->roster_date->toDateString(), [$rosterEntityId]);

        return redirect()->back()->with('status', 'Shift assignment removed.');
    }

    /**
     * Copy schedule from the previous week into the current week.
     */
    public function copyPreviousWeek(Request $request, EntityContext $entityContext): RedirectResponse
    {
        $companyIds = $this->allowedCompanyIds($request, $entityContext);
        $requestedCompany = $request->integer('company_id') ?: null;
        $targetIds = $requestedCompany && in_array($requestedCompany, $companyIds, true) ? [$requestedCompany] : $companyIds;

        $targetWeekStart = Carbon::parse($request->input('week_start', now()->startOfWeek()->toDateString()))->startOfWeek();
        $sourceWeekStart = (clone $targetWeekStart)->subWeek();

        $sourceRosters = ShiftRoster::query()
            ->withoutEntityScope()
            ->whereIn('entity_id', $targetIds)
            ->whereBetween('roster_date', [$sourceWeekStart->toDateString(), (clone $sourceWeekStart)->endOfWeek()->toDateString()])
            ->get();

        if ($sourceRosters->isEmpty()) {
            return redirect()->back()->withErrors(['week_start' => 'No roster shifts found in the previous week to copy.']);
        }

        foreach ($sourceRosters as $src) {
            // Carbon 3 diffs are signed: measure from the week start forward so the offset is 0–6.
            $dayOffset = (int) $sourceWeekStart->diffInDays(Carbon::parse($src->roster_date));
            $targetDate = (clone $targetWeekStart)->addDays($dayOffset)->toDateString();

            ShiftRoster::withoutEntityScope()->updateOrCreate(
                [
                    'employee_id' => $src->employee_id,
                    'roster_date' => $targetDate,
                ],
                [
                    'entity_id' => $src->entity_id,
                    'shift_template_id' => $src->shift_template_id,
                    'shift_name' => $src->shift_name,
                    'shift_start' => $src->shift_start,
                    'shift_end' => $src->shift_end,
                    'break_minutes' => $src->break_minutes,
                    'break_start' => $src->break_start,
                    'grace_minutes' => $src->grace_minutes,
                    'is_rest_day' => $src->is_rest_day,
                    'duty_tag' => $src->duty_tag,
                    'status' => ShiftRoster::STATUS_DRAFT, // pasted as draft so manager can review before publish
                    'notes' => $src->notes ? "Copied: {$src->notes}" : 'Copied from previous week',
                ]
            );
        }

        return redirect()->back()->with('status', 'Previous week roster copied as drafts. Review and publish when ready.');
    }

    /**
     * Whether a custom roster row has the exact same shift hours as the employee's normal shift.
     *
     * @param  array{id: int|null, name: string, start: string, end: string, break_minutes: int, grace_minutes: int}  $default
     */
    private function matchesNormalShift(ShiftRoster $roster, ?ShiftTemplate $defaultTpl, array $default): bool
    {
        $normalStart = Carbon::parse($defaultTpl?->start_time ?? $default['start'])->format('H:i:s');
        $normalEnd = Carbon::parse($defaultTpl?->end_time ?? $default['end'])->format('H:i:s');

        return $roster->shift_start === $normalStart
            && $roster->shift_end === $normalEnd
            && (int) $roster->break_minutes === (int) ($defaultTpl?->break_minutes ?? $default['break_minutes']);
    }

    /**
     * @return list<int>
     */
    private function allowedCompanyIds(Request $request, EntityContext $entityContext): array
    {
        $ids = $request->user()?->directoryEntities()->pluck('entities.id')->map(fn ($id) => (int) $id)->all() ?? [];

        return $ids !== [] ? $ids : array_values(array_filter([(int) $entityContext->id()]));
    }

    /**
     * A day already paid by an approved payroll keeps the schedule it was paid on.
     */
    private function assertDayOpen(int $employeeId, string $date): void
    {
        $locked = DtrEntry::query()
            ->withoutEntityScope()
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $date)
            ->where('status', DtrEntry::STATUS_LOCKED)
            ->exists();

        if ($locked) {
            throw ValidationException::withMessages(['roster_date' => 'Payroll for this day is already approved, so its shift can no longer change.']);
        }
    }

    /**
     * Re-run lateness, undertime and overtime for time records already on these days, against the new schedule.
     *
     * @param  list<int>  $entityIds
     */
    private function recomputeDays(?int $employeeId, string $from, string $to, array $entityIds = []): void
    {
        DtrEntry::query()
            ->withoutEntityScope()
            ->when($entityIds !== [], fn ($q) => $q->whereIn('entity_id', $entityIds))
            ->whereBetween('work_date', [$from, $to])
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->where('status', '!=', DtrEntry::STATUS_LOCKED)
            ->with(['employee' => fn ($q) => $q->withoutGlobalScope('entity')])
            ->get()
            ->each(fn (DtrEntry $dtr) => $this->attendanceCalculator->compute($dtr, $dtr->employee)->save());
    }
}
