<?php

namespace App\Http\Controllers\EmployeeManagement;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\AttendanceRequest;
use App\Models\DtrEntry;
use App\Models\Employee;
use App\Models\Entity;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\People\AttendanceRequestService;
use App\Services\People\EmployeeRequestFeed;
use App\Services\People\EmployeeResolver;
use App\Services\People\LeaveService;
use App\Support\EntityContext;
use App\Support\PrivateFiles;
use App\Support\SystemSettings;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Employee Requests — one place to file and decide every request an employee can make:
 * leave (any type in the leave catalogue), overtime, time correction and official business, plus reporting an
 * absence (an absence notice is recorded, not decided).
 * (Undertime is deducted automatically and schedules are set by HR, so neither is filed any more.)
 *
 * Leave lives in leave_requests (credits, ledger, DTR sync via LeaveService); the day-level
 * requests live in attendance_requests (AttendanceRequestService). This controller merges both
 * into one feed and serves three perspectives:
 *  - Employee (linked employee, cannot approve): files requests, tracks them, sees own balances.
 *  - Approver (requests.approve, the owner): approvals inbox for the
 *    kinds they may decide, who's out, team history and balances, filing on behalf.
 *  - Viewer (view rights, no linked employee, cannot approve — e.g. Accounting Retainer): team history and
 *    balances, read-only.
 */
class EmployeeRequestsController extends Controller
{
    public const KINDS = ['leave', ...AttendanceRequest::TYPES];

    private const VIEWS = ['mine', 'inbox', 'all', 'balances'];

    private const STATUSES = ['pending', 'approved', 'declined', 'cancelled', AttendanceRequest::STATUS_NOTED];

    public function __construct(
        protected LeaveService $leaveService,
        protected AttendanceRequestService $attendanceRequests,
        protected EmployeeResolver $employeeResolver,
        protected EmployeeRequestFeed $requestFeed
    ) {}

    public function index(Request $request, EntityContext $entityContext, SystemSettings $settings): Response
    {
        $entityId = $entityContext->id();
        $user = $request->user();
        $self = $this->employeeResolver->forUser($user, $entityId);
        $perspective = $this->perspective($user, $self);
        $today = Carbon::today();
        $year = (int) $request->integer('year', (int) $today->year);

        $views = array_values(array_filter(self::VIEWS, fn ($v) => match ($v) {
            'mine' => $perspective['hasSelf'],
            'inbox' => $perspective['canReview'],
            'all', 'balances' => $perspective['canViewTeam'],
        }));
        $defaultView = $perspective['canReview'] ? 'inbox' : ($perspective['hasSelf'] ? 'mine' : 'all');
        $view = in_array($request->query('view'), $views, true) ? $request->query('view') : $defaultView;

        $kind = in_array($request->query('kind'), self::KINDS, true) ? $request->query('kind') : '';
        $status = in_array($request->query('status'), [...self::STATUSES, 'all'], true) ? $request->query('status') : 'all';
        $employeeId = $view === 'all' ? ($request->integer('employee_id') ?: null) : null;
        // Tables: search, sort and page size (the approvals inbox defaults to oldest-first).
        $search = trim((string) $request->query('q', ''));
        $sort = in_array($request->query('sort'), ['filed', 'date'], true) ? $request->query('sort') : '';
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $perPage = in_array($request->integer('per_page'), [10, 15, 25, 50, 100], true) ? $request->integer('per_page') : 15;
        // Time corrections are decided on the day itself in Time & Attendance › Timesheets, not here.
        $approvable = array_values(array_diff($this->approvableKinds($perspective), [AttendanceRequest::TYPE_CORRECTION]));

        $companies = $user
            ? $user->directoryEntities()->orderBy('name')->get(['entities.id', 'entities.code', 'entities.name'])
            : collect();
        $companyIds = $companies->pluck('id')->all() ?: array_filter([(int) $entityId]);
        $teamEntityIds = $perspective['canViewTeam'] ? $companyIds : array_filter([(int) $entityId]);

        // --- Feed for the current view ------------------------------------------------------
        $feed = null;
        $statusCounts = null;
        if ($view !== 'balances') {
            $scope = $this->requestFeed->query($view === 'mine' ? $entityId : $teamEntityIds);
            match ($view) {
                'mine' => $scope->where('employee_id', $self->id),
                'inbox' => $scope->whereIn('kind', $approvable)->when($self, fn ($q) => $q->where('employee_id', '!=', $self->id)),
                'all' => $scope->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId)),
            };
            $scope->when($kind !== '', fn ($q) => $q->where('kind', $kind));
            $scope->when($search !== '', function ($q) use ($search, $view, $teamEntityIds) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $q->where(function ($w) use ($like, $view, $teamEntityIds) {
                    $w->where('reason', 'like', $like)
                        ->orWhere('destination', 'like', $like)
                        ->orWhere('type_name', 'like', $like);
                    if ($view !== 'mine') {
                        $w->orWhereIn('employee_id', Employee::query()
                            ->withoutEntityScope()
                            ->whereIn('entity_id', $teamEntityIds ?: [0])
                            ->where(fn ($e) => $e
                                ->where('firstname', 'like', $like)
                                ->orWhere('lastname', 'like', $like)
                                ->orWhere('employee_code', 'like', $like)
                                ->orWhereIn('entity_id', Entity::query()->where('name', 'like', $like)->orWhere('code', 'like', $like)->select('id')))
                            ->select('id'));
                    }
                });
            });

            $statusCounts = (clone $scope)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

            $rows = $scope
                ->when($view === 'inbox', fn ($q) => $q->where('status', 'pending'))
                ->when($view !== 'inbox' && $status !== 'all', fn ($q) => $q->where('status', $status))
                ->when($sort === '' && $view === 'inbox', fn ($q) => $q->orderBy('created_at'))
                ->when($sort === '' && $view !== 'inbox', fn ($q) => $q->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('created_at'))
                ->when($sort !== '', fn ($q) => $q->orderBy($sort === 'date' ? 'date_from' : 'created_at', $dir))
                ->orderByDesc('id')
                ->paginate($perPage)
                ->withQueryString();

            $feed = $rows->setCollection($this->requestFeed->present($rows->getCollection()));
        }

        // --- Badges ---------------------------------------------------------------------------
        $inboxByKind = $perspective['canReview']
            ? $this->requestFeed->query($teamEntityIds)
                ->where('status', 'pending')
                ->whereIn('kind', $approvable)
                ->when($self, fn ($q) => $q->where('employee_id', '!=', $self->id))
                ->selectRaw('kind, count(*) as total')
                ->groupBy('kind')
                ->pluck('total', 'kind')
                ->map(fn ($n) => (int) $n)
            : collect();
        $myPending = $self ? $this->requestFeed->query($entityId)->where('employee_id', $self->id)->where('status', 'pending')->count() : 0;

        $leaveTypes = LeaveType::query()->where('is_active', true)->orderBy('sort_order')->get();

        return Inertia::render('employee-management/requests/page', [
            'perspective' => $perspective,
            'views' => $views,
            'view' => $view,
            'filters' => [
                'kind' => $kind,
                'status' => $view === 'inbox' ? 'pending' : $status,
                'employee_id' => $employeeId,
                'year' => $year,
                'q' => $search,
                'sort' => $sort,
                'dir' => $dir,
                'per_page' => $perPage,
            ],
            'feed' => $feed,
            'statusCounts' => $statusCounts ? collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($statusCounts[$s] ?? 0)]) : null,
            'badges' => [
                'mine' => $myPending,
                'inbox' => (int) $inboxByKind->sum(),
                'inboxByKind' => $inboxByKind,
                'corrections' => $perspective['canApproveAttendance']
                    ? AttendanceRequest::query()->withoutEntityScope()->whereIn('entity_id', $teamEntityIds ?: [0])->where('request_type', AttendanceRequest::TYPE_CORRECTION)->where('status', 'pending')
                        ->when($self, fn ($q) => $q->where('employee_id', '!=', $self->id))->count()
                    : 0,
            ],
            'self' => $self ? [
                ...$self->only(['id', 'entity_id', 'employee_code', 'firstname', 'lastname', 'name', 'avatar_url', 'position', 'gender', 'leave_type_ids']),
                'balances' => $this->leaveService->balanceSummary($self, $year, $leaveTypes),
                'upcoming' => $this->outOfOffice($entityId, $today, $today->copy()->addDays(60), $self->id)->take(5)->values(),
            ] : null,
            'team' => $perspective['canViewTeam'] ? [
                'out' => $this->outOfOffice($teamEntityIds, $today, $today->copy()->addDays(13)),
                'stats' => $this->teamStats($teamEntityIds, $today, $approvable, $self),
            ] : null,
            'teamBalances' => $view === 'balances' ? $this->teamBalances($teamEntityIds, $year, $leaveTypes) : null,
            'employees' => $perspective['canViewTeam'] || $perspective['canFileOnBehalf']
                ? Employee::query()
                    ->withoutEntityScope()
                    ->whereIn('entity_id', $companyIds ?: [0])
                    ->where('is_active', true)
                    ->with('entity:id,code,name')
                    ->orderBy('lastname')
                    ->get(['id', 'entity_id', 'employee_code', 'firstname', 'middlename', 'lastname', 'avatar', 'position', 'gender', 'leave_type_ids'])
                : [],
            'companies' => $companies->map(fn ($c) => $c->only(['id', 'code', 'name']))->values()->all(),
            'leaveTypes' => $leaveTypes->map(fn (LeaveType $t) => [
                ...$t->only([
                    'id', 'code', 'name', 'legal_basis', 'is_paid', 'balance_tracked', 'annual_entitlement', 'max_days_per_filing',
                    'counts_calendar_days', 'gender', 'min_service_months', 'attachment_required_after_days', 'allow_half_day',
                ]),
                // The notice in force: the type's own or the company's (Admin › System Settings), whichever is longer.
                'min_notice_days' => $t->noticeDays(),
                // Filings longer than `days` consecutive days need `notice` days (company notice types only).
                'long_notice' => $t->companyNoticeApplies() ? ['days' => $settings->longLeaveDays(), 'notice' => $settings->longLeaveNoticeDays()] : null,
            ]),
            // When approved overtime is counted (Admin › System Settings), explained on the overtime form.
            'overtimePolicy' => [
                'break_minutes' => $settings->overtimeBreakMinutes(),
                'ceiling' => $settings->overtimeCeiling(),
            ],
            'today' => $today->toDateString(),
        ]);
    }

    /**
     * File any request. `kind` picks the request; HR may file on behalf of an employee.
     */
    public function store(Request $request, EntityContext $entityContext): RedirectResponse
    {
        $entityId = $entityContext->id();
        $user = $request->user();
        $self = $this->employeeResolver->forUser($user, $entityId);
        $perspective = $this->perspective($user, $self);

        $kind = $request->validate(
            ['kind' => ['required', Rule::in(['leave', ...AttendanceRequest::FILEABLE_TYPES])]],
            ['kind.in' => match ($request->input('kind')) {
                AttendanceRequest::TYPE_UNDERTIME => 'Undertime no longer needs a request: leaving before your shift ends is deducted automatically.',
                AttendanceRequest::TYPE_SCHEDULE_CHANGE => 'Schedule changes are no longer requested. Ask HR to update your shift or rest days.',
                default => 'Choose a valid request type.',
            }],
        )['kind'];
        $isLeave = $kind === 'leave';

        if (! ($isLeave ? $perspective['canFileLeave'] : $perspective['canFileAttendance'])) {
            abort(403);
        }

        $onBehalf = $perspective['canFileOnBehalf'];
        $allowedEntities = $user ? $user->directoryEntities()->pluck('entities.id')->all() : array_filter([$entityId]);
        $employee = $onBehalf && $request->filled('employee_id')
            ? Employee::query()->withoutEntityScope()->whereIn('entity_id', $allowedEntities ?: [0])->findOrFail($request->integer('employee_id'))
            : $self;

        if (! $employee) {
            throw ValidationException::withMessages(['employee_id' => 'No active employee profile is linked to your account.']);
        }

        $filedCount = 1;
        if ($isLeave) {
            $validated = $request->validate($this->leaveService->rules());
            $leaveType = $this->leaveService->resolveLeaveType($validated['leave_type_id'] ?? null, $validated['leave_type'] ?? null);
            $attachmentPath = $request->file('attachment')?->store('leave-attachments', PrivateFiles::DISK);

            if (! empty($validated['date_ranges'])) {
                $filed = $this->leaveService->fileMany($employee, $leaveType, $validated['date_ranges'], [
                    'reason' => $validated['reason'],
                    'attachment_path' => $attachmentPath,
                ], $user);
                $filedCount = $filed->count();
            } else {
                $this->leaveService->file($employee, $leaveType, [
                    'start_date' => $validated['start_date'],
                    'end_date' => $validated['end_date'],
                    'half_day' => $validated['half_day'] ?? null,
                    'reason' => $validated['reason'],
                    'attachment_path' => $attachmentPath,
                ], $user);
            }
            $label = $leaveType->name;
        } else {
            $request->merge(['request_type' => $kind]);
            $validated = $request->validate($this->attendanceRequests->rules(), $this->attendanceRequests->messages());
            if (! empty($validated['date_ranges'])) {
                $filed = $this->attendanceRequests->fileMany($employee, $validated['date_ranges'], $validated, $user);
                $filedCount = $filed->count();
            } else {
                $this->attendanceRequests->file($employee, $validated, $user);
            }
            $label = AttendanceRequest::LABELS[$kind];
        }

        $who = $employee->id === $self?->id ? '' : " for {$employee->name}";

        if ($kind === AttendanceRequest::TYPE_ABSENCE_NOTICE) {
            if ($filedCount > 1) {
                return redirect()->back()->with('status', "{$filedCount} absence notices reported{$who}. Those days are unpaid unless leave is filed and approved.");
            }

            return redirect()->back()->with('status', "Absence reported{$who}. It is unpaid unless leave is filed and approved for the day.");
        }

        if ($filedCount > 1) {
            return redirect()->back()->with('status', "{$filedCount} {$label} requests filed{$who}. They are now waiting for approval.");
        }

        return redirect()->back()->with('status', "{$label} request filed{$who}. It is now waiting for approval.");
    }

    public function reopen(Request $request, EntityContext $entityContext, string $source, int $id): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasRole(RoleEnum::Admin->value) && $this->employeeResolver->may($user, 'requests.approve'), 403);

        DB::transaction(function () use ($user, $entityContext, $source, $id) {
            $model = $source === 'leave' ? LeaveRequest::class : AttendanceRequest::class;
            $item = $model::withoutEntityScope()->lockForUpdate()->findOrFail($id);
            $this->assertEntity($item->entity_id, $user, $entityContext);
            $employee = $item->employee()->lockForUpdate()->firstOrFail();
            abort_if($employee->user_id === $user->id, 403);

            $leave = $item instanceof LeaveRequest;
            if ($item->status !== ($leave ? LeaveRequest::STATUS_DECLINED : 'rejected')) {
                throw ValidationException::withMessages(['status' => 'Only declined or rejected requests can be reopened.']);
            }

            $start = $leave ? $item->start_date : $item->work_date;
            $end = $leave ? $item->end_date : $item->work_date;
            if (DtrEntry::withoutEntityScope()->where('employee_id', $employee->id)
                ->whereDate('work_date', '>=', $start)->whereDate('work_date', '<=', $end)
                ->where('status', DtrEntry::STATUS_LOCKED)->exists()) {
                throw ValidationException::withMessages(['status' => 'Payroll is locked for the requested dates.']);
            }

            if ($leave) {
                $this->leaveService->reopen($item, $user);

                return;
            }

            if (AttendanceRequest::withoutEntityScope()->where('employee_id', $employee->id)
                ->whereDate('work_date', $start)->where('request_type', $item->request_type)
                ->whereIn('status', ['pending', 'approved', AttendanceRequest::STATUS_NOTED])->exists()) {
                throw ValidationException::withMessages(['status' => 'An active request of this type already covers that day.']);
            }

            $item->update(['status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null, 'review_remarks' => null]);
        });

        return back()->with('status', 'Request returned to pending review.');
    }

    public function reviewLeave(Request $request, LeaveRequest $leaveRequest, EntityContext $entityContext): RedirectResponse
    {
        $this->assertEntity($leaveRequest->entity_id, $request->user(), $entityContext);
        if (! $this->employeeResolver->may($request->user(), 'requests.approve')) {
            abort(403);
        }

        $validated = $this->validateDecision($request);
        if ($validated['decision'] === 'approved') {
            $this->leaveService->approve($leaveRequest, $request->user());
        } else {
            $this->leaveService->decline($leaveRequest, $request->user(), $validated['remarks']);
        }

        return redirect()->back()->with('status', "Leave {$validated['decision']} for {$leaveRequest->employee?->name}.");
    }

    public function reviewAttendance(Request $request, AttendanceRequest $attendanceRequest, EntityContext $entityContext): RedirectResponse
    {
        $this->assertEntity($attendanceRequest->entity_id, $request->user(), $entityContext);
        if (! $this->employeeResolver->may($request->user(), 'requests.approve')) {
            abort(403);
        }

        $validated = $this->validateDecision($request);
        $status = $validated['decision'] === 'approved' ? 'approved' : 'rejected';
        $this->attendanceRequests->review($attendanceRequest, $request->user(), $status, $validated['remarks'] ?? null);

        return redirect()->back()->with('status', "{$attendanceRequest->label()} {$validated['decision']} for {$attendanceRequest->employee?->name}.");
    }

    public function cancelLeave(Request $request, LeaveRequest $leaveRequest, EntityContext $entityContext): RedirectResponse
    {
        $this->assertEntity($leaveRequest->entity_id, $request->user(), $entityContext);
        $this->assertOwnerOr($request->user(), $leaveRequest->employee_id, $leaveRequest->entity_id, 'requests.manage');

        // Once approved leave has begun, only whoever handles employees' requests can withdraw it (the days may
        // already be paid).
        if ($leaveRequest->status === LeaveRequest::STATUS_APPROVED
            && $leaveRequest->start_date->lte(Carbon::today())
            && ! $this->employeeResolver->may($request->user(), 'requests.manage')) {
            throw ValidationException::withMessages(['status' => 'This leave has already started. Ask HR to cancel it.']);
        }

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null;
        $this->leaveService->cancel($leaveRequest, $request->user(), $reason ?: 'Withdrawn by the employee.');

        return redirect()->back()->with('status', 'Leave request cancelled and credits restored.');
    }

    /**
     * The supporting document of a leave request, for the employee who filed it and whoever decides on or handles
     * employees' requests.
     */
    public function leaveAttachment(Request $request, LeaveRequest $leaveRequest, EntityContext $entityContext): StreamedResponse
    {
        $this->assertEntity($leaveRequest->entity_id, $request->user(), $entityContext);
        $this->assertOwnerOr($request->user(), $leaveRequest->employee_id, $leaveRequest->entity_id, 'requests.approve', 'requests.manage');
        abort_unless($leaveRequest->attachment_path, 404);

        return PrivateFiles::response($leaveRequest->attachment_path);
    }

    /**
     * The supporting document of an official business request, for the employee who filed it and attendance approvers.
     */
    public function attendanceAttachment(Request $request, AttendanceRequest $attendanceRequest, EntityContext $entityContext): StreamedResponse
    {
        $this->assertEntity($attendanceRequest->entity_id, $request->user(), $entityContext);
        $this->assertOwnerOr($request->user(), $attendanceRequest->employee_id, $attendanceRequest->entity_id, 'requests.approve', 'requests.manage');
        abort_unless($attendanceRequest->attachment_path, 404);

        return PrivateFiles::response($attendanceRequest->attachment_path);
    }

    public function cancelAttendance(Request $request, AttendanceRequest $attendanceRequest, EntityContext $entityContext): RedirectResponse
    {
        $this->assertEntity($attendanceRequest->entity_id, $request->user(), $entityContext);
        $this->assertOwnerOr($request->user(), $attendanceRequest->employee_id, $attendanceRequest->entity_id, 'requests.manage');

        $this->attendanceRequests->cancel($attendanceRequest);

        return redirect()->back()->with('status', $attendanceRequest->request_type === AttendanceRequest::TYPE_ABSENCE_NOTICE
            ? 'Absence notice withdrawn.'
            : "{$attendanceRequest->label()} request cancelled.");
    }

    // -----------------------------------------------------------------------------------------

    /**
     * @return array<string, bool>
     */
    private function perspective(?User $user, ?Employee $self): array
    {
        // Deciding on requests and handling them for employees are the owner's (requests.approve, requests.manage).
        $canReview = $this->employeeResolver->may($user, 'requests.approve');
        $canHandle = $this->employeeResolver->may($user, 'requests.manage');

        return [
            'hasSelf' => (bool) $self,
            'canApproveLeave' => $canReview,
            'canApproveAttendance' => $canReview,
            'canReview' => $canReview,
            // Staff who manage time records or payroll see everyone's requests, read only.
            'canViewTeam' => $canReview || $canHandle || ! $self || $this->employeeResolver->isHr($user, 'attendance.manage'),
            'canFileLeave' => (bool) $user?->canAny(['leave.file', 'payroll.manage']),
            'canFileAttendance' => (bool) $user?->canAny(['attendance.view', 'attendance.punch', 'attendance.manage', 'payroll.view', 'payroll.manage']),
            'canFileOnBehalf' => $canHandle,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function approvableKinds(array $perspective): array
    {
        return array_values(array_merge(
            $perspective['canApproveLeave'] ? ['leave'] : [],
            $perspective['canApproveAttendance'] ? AttendanceRequest::TYPES : [],
        ));
    }

    /**
     * Approved leave and official business overlapping a window — "who's out".
     *
     * @param  int|list<int>|null  $entityId
     */
    private function outOfOffice(int|array|null $entityId, Carbon $from, Carbon $to, ?int $employeeId = null): Collection
    {
        $whereEntity = fn ($q) => is_array($entityId)
            ? $q->whereIn('entity_id', $entityId ?: [0])
            : $q->where('entity_id', $entityId);

        $employeeRelation = [
            'employee' => fn ($q) => $q->withoutGlobalScope('entity')
                ->select(['id', 'entity_id', 'employee_code', 'firstname', 'middlename', 'lastname', 'avatar', 'position', 'gender'])
                ->with('entity:id,code,name'),
        ];

        $leaves = LeaveRequest::query()
            ->withoutEntityScope()
            ->with([...$employeeRelation, 'type:id,code,name'])
            ->tap($whereEntity)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $to)
            ->whereDate('end_date', '>=', $from)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->get()
            ->map(fn (LeaveRequest $l) => [
                'key' => "leave-{$l->id}",
                'kind' => 'leave',
                'title' => $l->type?->name ?? 'Leave',
                'employee' => $l->employee,
                'date_from' => $l->start_date->toDateString(),
                'date_to' => $l->end_date->toDateString(),
                'days' => (float) $l->days_count,
                'half_day' => $l->half_day,
            ]);

        $business = AttendanceRequest::query()
            ->withoutEntityScope()
            ->with($employeeRelation)
            ->tap($whereEntity)
            ->where('request_type', AttendanceRequest::TYPE_OFFICIAL_BUSINESS)
            ->where('status', 'approved')
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->get()
            ->map(fn (AttendanceRequest $a) => [
                'key' => "attendance-{$a->id}",
                'kind' => $a->request_type,
                'title' => $a->destination ? "Official business · {$a->destination}" : 'Official business',
                'employee' => $a->employee,
                'date_from' => $a->work_date->toDateString(),
                'date_to' => $a->work_date->toDateString(),
                'time_from' => $a->requested_time_in,
                'time_to' => $a->requested_time_out,
            ]);

        return $leaves->concat($business)->sortBy('date_from')->values();
    }

    /**
     * @param  int|list<int>|null  $entityId
     */
    private function teamStats(int|array|null $entityId, Carbon $today, array $approvable, ?Employee $self): array
    {
        $whereEntity = fn ($q) => is_array($entityId)
            ? $q->whereIn('entity_id', $entityId ?: [0])
            : $q->where('entity_id', $entityId);

        $oldest = $approvable
            ? $this->requestFeed->query($entityId)->where('status', 'pending')->whereIn('kind', $approvable)
                ->when($self, fn ($q) => $q->where('employee_id', '!=', $self->id))
                ->min('created_at')
            : null;

        $month = [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()];
        $decidedThisMonth = LeaveRequest::query()->withoutEntityScope()->tap($whereEntity)->whereIn('status', ['approved', 'declined'])->whereBetween('approved_at', $month)->count()
            + AttendanceRequest::query()->withoutEntityScope()->tap($whereEntity)->whereIn('status', ['approved', 'rejected'])->whereBetween('reviewed_at', $month)->count();

        $leaveDaysThisMonth = (float) LeaveRequest::query()
            ->withoutEntityScope()
            ->tap($whereEntity)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereBetween('start_date', [$month[0]->toDateString(), $month[1]->toDateString()])
            ->sum('days_count');

        return [
            'oldestPendingDays' => $oldest ? (int) Carbon::parse($oldest)->startOfDay()->diffInDays($today) : null,
            'decidedThisMonth' => $decidedThisMonth,
            'leaveDaysThisMonth' => $leaveDaysThisMonth,
        ];
    }

    /**
     * @param  int|list<int>|null  $entityId
     */
    private function teamBalances(int|array|null $entityId, int $year, Collection $leaveTypes): array
    {
        $whereEntity = fn ($q) => is_array($entityId)
            ? $q->whereIn('entity_id', $entityId ?: [0])
            : $q->where('entity_id', $entityId);

        $employees = Employee::query()
            ->withoutEntityScope()
            ->tap($whereEntity)
            ->where('is_active', true)
            ->with('entity:id,code,name')
            ->orderBy('lastname')
            ->get();

        $balances = LeaveBalance::query()
            ->withoutEntityScope()
            ->tap($whereEntity)
            ->where('year', $year)
            ->get()
            ->groupBy('employee_id');

        return $employees->map(fn (Employee $e) => [
            'employee' => $e->only(['id', 'entity_id', 'employee_code', 'firstname', 'lastname', 'name', 'avatar_url', 'position']) + [
                'entity' => $e->entity ? $e->entity->only(['id', 'code', 'name']) : null,
            ],
            'balances' => collect($this->leaveService->balanceSummary($e, $year, $leaveTypes, ($balances->get($e->id) ?? collect())->keyBy('leave_type_id')))
                ->keyBy('code'),
        ])->all();
    }

    private function validateDecision(Request $request): array
    {
        return $request->validate([
            'decision' => ['required', 'in:approved,declined'],
            'remarks' => ['nullable', 'required_if:decision,declined', 'string', 'max:255'],
        ], [
            'remarks.required_if' => 'Tell the employee why the request was declined.',
        ]);
    }

    private function assertEntity(?int $entityId, ?User $user, EntityContext $entityContext): void
    {
        $allowed = $user
            ? $user->directoryEntities()->pluck('entities.id')->map(fn ($id) => (int) $id)->all()
            : array_filter([(int) $entityContext->id()]);

        if (! in_array((int) $entityId, $allowed, true)) {
            abort(404);
        }
    }

    /** The employee the request is for, or a user holding one of these permissions. */
    private function assertOwnerOr(User $user, int $employeeId, ?int $entityId, string ...$abilities): void
    {
        if ($this->employeeResolver->may($user, ...$abilities)) {
            return;
        }

        if ($this->employeeResolver->forUser($user, $entityId)?->id !== $employeeId) {
            abort(403);
        }
    }
}
