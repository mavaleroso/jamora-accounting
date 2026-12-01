<?php

namespace App\Services\People;

use App\Models\AttendanceRequest;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\ShiftRoster;
use App\Models\User;
use App\Support\PrivateFiles;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Filing, review and withdrawal of day-level employee requests (see AttendanceRequest for the types).
 * Shared by Time & Attendance and Employee Requests so both enforce the same rules.
 */
class AttendanceRequestService
{
    private const PUNCHES = ['time_in', 'break_out', 'break_in', 'time_out'];

    /** Types that support filing across dynamic date ranges (time corrections are per-day punch edits). */
    public const MULTI_DATE_TYPES = [
        AttendanceRequest::TYPE_OVERTIME,
        AttendanceRequest::TYPE_OFFICIAL_BUSINESS,
        AttendanceRequest::TYPE_ABSENCE_NOTICE,
    ];

    private const MAX_DAYS_PER_FILING = 31;

    public function __construct(protected AttendanceCalculator $attendanceCalculator) {}

    /**
     * Validation rules for filing. Type-specific checks that need the schedule or DTR run in file() / fileMany().
     */
    public function rules(): array
    {
        return [
            'request_type' => ['required', Rule::in(AttendanceRequest::FILEABLE_TYPES)],
            'date_ranges' => ['nullable', 'array', 'min:1', 'max:31'],
            'date_ranges.*.start_date' => ['required_with:date_ranges', 'date'],
            'date_ranges.*.end_date' => ['required_with:date_ranges', 'date', 'after_or_equal:date_ranges.*.start_date'],
            'work_date' => ['required_without:date_ranges', 'nullable', 'date'],
            'dtr_entry_id' => ['nullable', 'exists:dtr_entries,id'],
            'requested_time_in' => ['nullable', 'date_format:H:i'],
            'requested_break_out' => ['nullable', 'date_format:H:i'],
            'requested_break_in' => ['nullable', 'date_format:H:i'],
            'requested_time_out' => ['nullable', 'date_format:H:i'],
            'destination' => ['nullable', 'required_if:request_type,official_business', 'string', 'max:255'],
            'requested_rest_day' => ['nullable', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            // Official business only: a travel order, invitation, memo or receipt.
            'attachment' => ['nullable', 'exclude_unless:request_type,official_business', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic', 'max:5120'],
        ];
    }

    public function messages(): array
    {
        return [
            'destination.required_if' => 'Where will you be? e.g. client site, supplier, government office.',
            'attachment.mimes' => 'Attach a PDF or a photo (JPG, PNG, WebP or HEIC).',
            'attachment.max' => 'The document must not be larger than 5 MB.',
        ];
    }

    public function file(Employee $employee, array $data, ?User $filedBy = null): AttendanceRequest
    {
        $type = $data['request_type'];
        $date = Carbon::parse($data['work_date'])->startOfDay();
        $dateStr = $date->toDateString();
        $today = Carbon::today();

        $times = collect(self::PUNCHES)->mapWithKeys(fn ($k) => [
            "requested_{$k}" => filled($data["requested_{$k}"] ?? null) ? Carbon::parse($data["requested_{$k}"])->format('H:i:s') : null,
        ]);

        $dtr = DtrEntry::query()
            ->withoutEntityScope()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $dateStr)
            ->first();

        $this->attendanceCalculator->assertEditable($dtr, 'work_date');

        $restDay = false;
        $noticeStatus = null;

        switch ($type) {
            case AttendanceRequest::TYPE_CORRECTION:
                $this->assertNotFuture($date, $today);
                if ($times->filter()->isEmpty()) {
                    throw ValidationException::withMessages(['requested_time_in' => 'Enter at least one corrected time.']);
                }
                break;

            case AttendanceRequest::TYPE_OVERTIME:
                // Pre-approval: filed before the work is rendered, with no hours. Once approved, all OT the
                // time clock records that day is payable (AttendanceCalculator::syncApprovedOt).
                $this->assertNotPast($date, $today, 'Overtime must be filed in advance — for today or a later day.');
                break;

            case AttendanceRequest::TYPE_OFFICIAL_BUSINESS:
                // Covers the whole scheduled day, so there are no times to file and nothing to clock.
                if ($this->attendanceCalculator->scheduleFor($employee, $date)->isRestDay) {
                    throw ValidationException::withMessages(['work_date' => 'That is a rest day. Official business covers a scheduled work day.']);
                }
                $times = collect();
                break;

            case AttendanceRequest::TYPE_UNDERTIME:
                $this->assertNotPast($date, $today, 'Undertime must be filed before you leave — for today or a later day.');
                if (! $times['requested_time_out']) {
                    throw ValidationException::withMessages(['requested_time_out' => 'Enter the time you need to leave.']);
                }
                if ($date->isSameDay($today) && $times['requested_time_out'] <= Carbon::now()->format('H:i:s')) {
                    throw ValidationException::withMessages(['requested_time_out' => 'That time has already passed. Undertime must be filed before you leave.']);
                }
                $schedule = $this->attendanceCalculator->scheduleFor($employee, $date);
                if ($schedule->isRestDay || ! $schedule->end) {
                    throw ValidationException::withMessages(['work_date' => 'You are not scheduled to work on this day.']);
                }
                if ($times['requested_time_out'] >= $schedule->end) {
                    throw ValidationException::withMessages([
                        'requested_time_out' => 'Your shift ends at '.Carbon::parse($schedule->end)->format('g:i A').'. Undertime must be earlier than that.',
                    ]);
                }
                $times = $times->only(['requested_time_out']);
                break;

            case AttendanceRequest::TYPE_ABSENCE_NOTICE:
                // Reported ahead, or as soon as possible after (it is then recorded as a late notice).
                $schedule = $this->attendanceCalculator->scheduleFor($employee, $date);
                if ($schedule->isRestDay || ! $schedule->start) {
                    throw ValidationException::withMessages(['work_date' => 'You are not scheduled to work on this day, so there is no absence to report.']);
                }
                if ($dtr && (filled($dtr->time_in) || filled($dtr->time_out))) {
                    throw ValidationException::withMessages(['work_date' => 'You already have a check-in for this day.']);
                }
                $times = collect();
                $noticeStatus = $this->noticeStatus($date, $schedule->start, Carbon::now());
                break;

            case AttendanceRequest::TYPE_SCHEDULE_CHANGE:
                $this->assertNotPast($date, $today, 'A change of schedule must be filed on or before the day itself.');
                $restDay = (bool) ($data['requested_rest_day'] ?? false);
                if ($restDay) {
                    $times = collect();
                } else {
                    $this->assertWindow($times['requested_time_in'], $times['requested_time_out'], 'Enter the new shift start and end.', allowOvernight: true);
                    $times = $times->only(['requested_time_in', 'requested_time_out']);
                }
                break;
        }

        $duplicate = AttendanceRequest::query()
            ->withoutEntityScope()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $dateStr)
            ->where('request_type', $type)
            ->whereIn('status', ['pending', AttendanceRequest::STATUS_NOTED])
            ->exists();

        if ($duplicate) {
            $label = strtolower(AttendanceRequest::LABELS[$type]);
            throw ValidationException::withMessages(['work_date' => $type === AttendanceRequest::TYPE_ABSENCE_NOTICE
                ? 'You have already reported an absence for this day.'
                : "There is already a pending {$label} request for this day."]);
        }

        // Stored only once the request is accepted, so a refused filing leaves no file behind.
        $attachment = $data['attachment'] ?? null;
        $attachmentPath = $type === AttendanceRequest::TYPE_OFFICIAL_BUSINESS && $attachment instanceof UploadedFile
            ? $attachment->store('official-business', PrivateFiles::DISK)
            : null;

        return AttendanceRequest::create([
            'entity_id' => $employee->entity_id,
            'employee_id' => $employee->id,
            'dtr_entry_id' => $dtr?->id ?? ($data['dtr_entry_id'] ?? null),
            'request_type' => $type,
            'work_date' => $dateStr,
            ...array_fill_keys(array_map(fn ($k) => "requested_{$k}", self::PUNCHES), null),
            ...$times->all(),
            'requested_ot_hours' => null,
            'destination' => $type === AttendanceRequest::TYPE_OFFICIAL_BUSINESS ? $data['destination'] : null,
            'requested_rest_day' => $restDay,
            'reason' => $data['reason'],
            'attachment_path' => $attachmentPath,
            'notice_status' => $noticeStatus,
            'status' => $type === AttendanceRequest::TYPE_ABSENCE_NOTICE ? AttendanceRequest::STATUS_NOTED : 'pending',
            'filed_by' => $filedBy?->id,
        ]);
    }

    /**
     * File one or more date ranges for multi-day attendance request types (overtime, official business, absence notice).
     * Rest days are skipped automatically for official business and absence notices; overtime keeps all days (rest-day OT
     * is allowed). All expanded days are validated before any attachment is saved or rows created.
     *
     * @param  list<array{start_date: string, end_date: string}>  $ranges
     * @param  array<string, mixed>  $data
     * @return Collection<int, AttendanceRequest>
     */
    public function fileMany(Employee $employee, array $ranges, array $data, ?User $filedBy = null): Collection
    {
        $type = $data['request_type'];

        if (! in_array($type, self::MULTI_DATE_TYPES, true)) {
            throw ValidationException::withMessages([
                'date_ranges' => 'This request type must be filed for a single day at a time.',
            ]);
        }

        if ($ranges === []) {
            throw ValidationException::withMessages([
                'date_ranges' => 'Add at least one date range.',
            ]);
        }

        $today = Carbon::today();
        $now = Carbon::now();

        $normalized = [];
        foreach (array_values($ranges) as $index => $row) {
            $start = Carbon::parse($row['start_date'])->startOfDay();
            $end = Carbon::parse($row['end_date'])->startOfDay();

            if ($end->lt($start)) {
                throw ValidationException::withMessages([
                    "date_ranges.{$index}.end_date" => 'End date cannot be earlier than start date.',
                ]);
            }

            $normalized[] = [
                'index' => $index,
                'start' => $start,
                'end' => $end,
            ];
        }

        $ordered = $normalized;
        usort($ordered, fn (array $a, array $b) => $a['start']->getTimestamp() <=> $b['start']->getTimestamp());

        foreach ($ordered as $i => $row) {
            if ($i > 0 && $row['start']->lte($ordered[$i - 1]['end'])) {
                throw ValidationException::withMessages([
                    "date_ranges.{$row['index']}.start_date" => 'This date range overlaps with another row in this request.',
                ]);
            }
        }

        $entries = [];
        foreach ($ordered as $row) {
            $idx = $row['index'];
            $errorKey = "date_ranges.{$idx}.start_date";
            $isSingleDay = $row['start']->equalTo($row['end']);
            $rowDates = [];

            foreach (CarbonPeriod::create($row['start'], $row['end']) as $date) {
                $dateStr = $date->toDateString();
                $dateLabel = $date->format('M j, Y');
                $noticeStatus = null;

                if ($type === AttendanceRequest::TYPE_OVERTIME) {
                    if ($date->lt($today)) {
                        throw ValidationException::withMessages([
                            $errorKey => 'Overtime must be filed in advance — for today or a later day.',
                        ]);
                    }
                } elseif ($type === AttendanceRequest::TYPE_OFFICIAL_BUSINESS) {
                    if ($this->attendanceCalculator->scheduleFor($employee, $date)->isRestDay) {
                        continue;
                    }
                } elseif ($type === AttendanceRequest::TYPE_ABSENCE_NOTICE) {
                    $schedule = $this->attendanceCalculator->scheduleFor($employee, $date);
                    if ($schedule->isRestDay || ! $schedule->start) {
                        continue;
                    }
                    $noticeStatus = $this->noticeStatus($date, $schedule->start, $now);
                }

                $dtr = DtrEntry::query()
                    ->withoutEntityScope()
                    ->where('employee_id', $employee->id)
                    ->whereDate('work_date', $dateStr)
                    ->first();

                $this->attendanceCalculator->assertEditable($dtr, $errorKey);

                if ($type === AttendanceRequest::TYPE_ABSENCE_NOTICE && $dtr && (filled($dtr->time_in) || filled($dtr->time_out))) {
                    throw ValidationException::withMessages([
                        $errorKey => "You already have a check-in for {$dateLabel}.",
                    ]);
                }

                $duplicate = AttendanceRequest::query()
                    ->withoutEntityScope()
                    ->where('employee_id', $employee->id)
                    ->whereDate('work_date', $dateStr)
                    ->where('request_type', $type)
                    ->whereIn('status', ['pending', AttendanceRequest::STATUS_NOTED])
                    ->exists();

                if ($duplicate) {
                    $label = strtolower(AttendanceRequest::LABELS[$type]);
                    throw ValidationException::withMessages([
                        $errorKey => $type === AttendanceRequest::TYPE_ABSENCE_NOTICE
                            ? "You have already reported an absence for {$dateLabel}."
                            : "There is already a pending {$label} request for {$dateLabel}.",
                    ]);
                }

                $rowDates[] = [
                    'work_date' => $dateStr,
                    'dtr_entry_id' => $dtr?->id,
                    'notice_status' => $noticeStatus,
                ];
            }

            if ($rowDates === []) {
                $message = $type === AttendanceRequest::TYPE_OFFICIAL_BUSINESS
                    ? ($isSingleDay
                        ? 'That is a rest day. Official business covers a scheduled work day.'
                        : 'The selected date range contains only rest days. Official business covers scheduled work days.')
                    : ($isSingleDay
                        ? 'You are not scheduled to work on this day, so there is no absence to report.'
                        : 'You are not scheduled to work on any of the selected days, so there is no absence to report.');

                throw ValidationException::withMessages([$errorKey => $message]);
            }

            foreach ($rowDates as $entry) {
                $entries[] = $entry;
                if (count($entries) > self::MAX_DAYS_PER_FILING) {
                    throw ValidationException::withMessages([
                        'date_ranges' => 'Cannot file more than '.self::MAX_DAYS_PER_FILING.' days in a single submission.',
                    ]);
                }
            }
        }

        // Store the attachment only once all dates pass validation.
        $attachment = $data['attachment'] ?? null;
        $attachmentPath = $type === AttendanceRequest::TYPE_OFFICIAL_BUSINESS && $attachment instanceof UploadedFile
            ? $attachment->store('official-business', PrivateFiles::DISK)
            : null;

        return DB::transaction(function () use ($employee, $type, $entries, $data, $attachmentPath, $filedBy) {
            $created = collect();
            $emptyPunches = array_fill_keys(array_map(fn ($k) => "requested_{$k}", self::PUNCHES), null);

            foreach ($entries as $entry) {
                $created->push(AttendanceRequest::create([
                    'entity_id' => $employee->entity_id,
                    'employee_id' => $employee->id,
                    'dtr_entry_id' => $entry['dtr_entry_id'],
                    'request_type' => $type,
                    'work_date' => $entry['work_date'],
                    ...$emptyPunches,
                    'requested_ot_hours' => null,
                    'destination' => $type === AttendanceRequest::TYPE_OFFICIAL_BUSINESS ? $data['destination'] : null,
                    'requested_rest_day' => false,
                    'reason' => $data['reason'],
                    'attachment_path' => $attachmentPath,
                    'notice_status' => $entry['notice_status'],
                    'status' => $type === AttendanceRequest::TYPE_ABSENCE_NOTICE ? AttendanceRequest::STATUS_NOTED : 'pending',
                    'filed_by' => $filedBy?->id,
                ]));
            }

            return $created;
        });
    }

    /**
     * Whether an absence reported at $reportedAt came in time: at least absence_notice_hours before the shift starts.
     */
    public function noticeStatus(Carbon $date, string $shiftStart, Carbon $reportedAt): string
    {
        $deadline = Carbon::parse($date->toDateString().' '.$shiftStart)->subHours((int) config('people.timekeeping.absence_notice_hours', 3));

        return $reportedAt->lte($deadline) ? AttendanceRequest::NOTICE_ON_TIME : AttendanceRequest::NOTICE_LATE;
    }

    /**
     * Approve or reject a pending request and apply its effect on the time record / roster.
     */
    public function review(AttendanceRequest $request, User $reviewer, string $status, ?string $remarks = null): AttendanceRequest
    {
        if ($request->status !== 'pending') {
            throw ValidationException::withMessages(['status' => "This request was already {$request->status}."]);
        }

        $employee = $request->employee ?? Employee::query()->withoutEntityScope()->withTrashed()->findOrFail($request->employee_id);
        if ($employee->user_id && $employee->user_id === $reviewer->id) {
            throw ValidationException::withMessages(['approver' => 'You cannot review your own request.']);
        }

        return DB::transaction(function () use ($request, $reviewer, $status, $remarks, $employee) {
            $dtr = DtrEntry::query()
                ->withoutEntityScope()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $request->work_date)
                ->first();

            if ($status === 'approved') {
                $this->attendanceCalculator->assertEditable($dtr, 'status');
            }

            $request->fill([
                'status' => $status,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_remarks' => $remarks,
            ]);
            if ($dtr) {
                $request->dtr_entry_id ??= $dtr->id;
            }
            // Saved before applying: payable OT and the daily close read approved requests.
            $request->save();

            if ($status === 'approved') {
                $this->apply($request, $employee, $dtr, $reviewer);
            }

            return $request->fresh();
        });
    }

    public function cancel(AttendanceRequest $request): AttendanceRequest
    {
        // An absence notice can be withdrawn until the day is over (e.g. the employee made it to work after all).
        $withdrawable = $request->status === AttendanceRequest::STATUS_NOTED && $request->work_date->gte(Carbon::today());
        if ($request->status !== 'pending' && ! $withdrawable) {
            throw ValidationException::withMessages(['status' => 'Only pending requests can be cancelled.']);
        }

        $request->update(['status' => 'cancelled']);

        return $request;
    }

    protected function apply(AttendanceRequest $request, Employee $employee, ?DtrEntry $dtr, User $reviewer): void
    {
        $date = $request->work_date->toDateString();

        switch ($request->request_type) {
            case AttendanceRequest::TYPE_CORRECTION:
                $dtr ??= new DtrEntry([
                    'entity_id' => $request->entity_id,
                    'employee_id' => $employee->id,
                    'work_date' => $date,
                ]);
                foreach (self::PUNCHES as $field) {
                    if ($request->{"requested_{$field}"}) {
                        $dtr->{$field} = $request->{"requested_{$field}"};
                    }
                }
                $dtr->source = $dtr->source ?: 'correction';
                $dtr->notes = trim(($dtr->notes ?? '')." [Correction approved: {$request->reason}]");
                // Changed punches are reviewed again before payroll, as with a manual edit.
                if ($dtr->status === DtrEntry::STATUS_APPROVED) {
                    $dtr->fill(['status' => DtrEntry::STATUS_OPEN, 'approved_by' => null, 'approved_at' => null]);
                }
                $this->attendanceCalculator->compute($dtr, $employee)->save();
                $request->update(['dtr_entry_id' => $request->dtr_entry_id ?? $dtr->id]);
                break;

            case AttendanceRequest::TYPE_OVERTIME:
                // No record means no OT rendered, so there is nothing to pay — don't create an empty day.
                if ($dtr) {
                    $this->attendanceCalculator->syncApprovedOt($dtr);
                    $dtr->notes = trim(($dtr->notes ?? '')." [OT approved: {$dtr->ot_hours_approved} hrs rendered]");
                    $dtr->save();
                }
                break;

            case AttendanceRequest::TYPE_OFFICIAL_BUSINESS:
                // Future days are filled by the daily close once the day has passed.
                if ($request->work_date->lte(Carbon::today())) {
                    $dtr = $this->attendanceCalculator->applyOfficialBusiness($dtr, $employee, $request);
                    $dtr->save();
                    $request->update(['dtr_entry_id' => $dtr->id]);
                }
                break;

            case AttendanceRequest::TYPE_UNDERTIME:
                // Authorised early out: undertime is still deducted (Art. 88), only the record is annotated.
                if ($dtr) {
                    $leaveAt = Carbon::parse($request->requested_time_out)->format('g:i A');
                    $dtr->notes = trim(($dtr->notes ?? '')." [Undertime approved: out at {$leaveAt}]");
                    $dtr->save();
                }
                break;

            case AttendanceRequest::TYPE_SCHEDULE_CHANGE:
                $current = $this->attendanceCalculator->scheduleFor($employee, $date);
                $roster = ShiftRoster::query()
                    ->withoutEntityScope()
                    ->where('employee_id', $employee->id)
                    ->whereDate('roster_date', $date)
                    ->first() ?? new ShiftRoster(['employee_id' => $employee->id, 'roster_date' => $date]);

                $roster->fill([
                    'entity_id' => $request->entity_id,
                    'shift_name' => $request->requested_rest_day ? 'Rest Day (change of schedule)' : 'Change of schedule',
                    'shift_start' => $request->requested_rest_day ? null : $request->requested_time_in,
                    'shift_end' => $request->requested_rest_day ? null : $request->requested_time_out,
                    'break_minutes' => $current->breakMinutes,
                    'grace_minutes' => $current->graceMinutes,
                    'is_rest_day' => (bool) $request->requested_rest_day,
                    'status' => ShiftRoster::STATUS_PUBLISHED,
                    'published_at' => now(),
                    'published_by' => $reviewer->id,
                    'notes' => "Approved change of schedule request #{$request->id}: {$request->reason}",
                ])->save();

                if ($dtr) {
                    $this->attendanceCalculator->compute($dtr, $employee)->save();
                }
                break;
        }
    }

    private function assertNotFuture(Carbon $date, Carbon $today): void
    {
        if ($date->gt($today)) {
            throw ValidationException::withMessages(['work_date' => 'You can only file this for today or past days.']);
        }
    }

    private function assertNotPast(Carbon $date, Carbon $today, string $message): void
    {
        if ($date->lt($today)) {
            throw ValidationException::withMessages(['work_date' => $message]);
        }
    }

    private function assertWindow(?string $from, ?string $to, string $missingMessage, bool $allowOvernight = false): void
    {
        if (! $from || ! $to) {
            throw ValidationException::withMessages(['requested_time_in' => $missingMessage]);
        }
        if (! $allowOvernight && $to <= $from) {
            throw ValidationException::withMessages(['requested_time_out' => 'The end time must be later than the start time.']);
        }
        if ($to === $from) {
            throw ValidationException::withMessages(['requested_time_out' => 'The start and end time cannot be the same.']);
        }
    }
}
