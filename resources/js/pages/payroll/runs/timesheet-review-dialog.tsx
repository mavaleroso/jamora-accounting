import { Link, router, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    AlertTriangle,
    ArrowRight,
    CalendarCheck2,
    Check,
    CheckCheck,
    CheckCircle2,
    ChevronDown,
    ChevronRight,
    Clock,
    ExternalLink,
    FileWarning,
    Loader2,
    Pencil,
    Plus,
    RefreshCw,
    RotateCcw,
    Search,
    ShieldAlert,
    X,
} from 'lucide-react';
import * as React from 'react';
import { PersonAvatar } from '@/components/person-avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { TimePicker } from '@/components/ui/time-picker';
import { hasAnyPermission } from '@/lib/permissions';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { ATTENDANCE_STATUS, fmtTime, RECORD_STATUS, TONE } from '../../employee-management/attendance/lib';
import { fmtDate, fmtRange, PAY_TYPE, PAYROLL_URL } from './lib';

type PendingCorrection = {
    id: number;
    requested_time_in: string | null;
    requested_break_out: string | null;
    requested_break_in: string | null;
    requested_time_out: string | null;
    reason: string;
};

type ReviewDay = {
    date: string;
    is_missing: boolean;
    is_past: boolean;
    is_today_or_past: boolean;
    dtr_id: number | null;
    time_in: string | null;
    break_out: string | null;
    break_in: string | null;
    time_out: string | null;
    scheduled_in: string | null;
    scheduled_out: string | null;
    regular_hours: number;
    ot_hours_approved: number;
    tardiness_minutes: number;
    undertime_minutes: number;
    day_type: string;
    attendance_status: string | null;
    status: 'open' | 'approved' | 'rejected' | 'locked' | null;
    notes: string | null;
    pending_correction: PendingCorrection | null;
};

type PendingRequestItem = {
    kind: 'attendance' | 'leave';
    id: number;
    type: string;
    date_label: string;
    reason: string;
};

type ReviewEmployeeRow = {
    employee: {
        id: number;
        employee_code: string;
        name: string;
        position: string | null;
        avatar_url: string | null;
        pay_type: string;
    };
    status: 'ready' | 'warning' | 'needs_attention';
    blocking_issues: number;
    pending_requests: number;
    scheduled_days: number;
    recorded_days: number;
    approved: number;
    locked: number;
    open: number;
    ready_to_approve: number;
    incomplete: number;
    rejected: number;
    missing_days: number;
    past_missing_days: number;
    pending_corrections: number;
    regular_hours: number;
    ot_hours: number;
    tardiness_minutes: number;
    undertime_minutes: number;
    days: ReviewDay[];
    pending_items: PendingRequestItem[];
};

type TimesheetReviewPayload = {
    period: {
        id: number;
        code: string;
        start_date: string;
        end_date: string;
        pay_date: string | null;
        cutoff_open: boolean;
        has_draft: boolean;
        run_id: number | null;
    };
    summary: {
        employees: number;
        ready_employees: number;
        employees_with_issues: number;
        approved: number;
        locked: number;
        open: number;
        ready_to_approve: number;
        incomplete: number;
        rejected: number;
        missing_days: number;
        past_missing_days: number;
        pending_corrections: number;
        pending_requests: number;
        total_regular_hours: number;
        total_ot_hours: number;
        is_ready: boolean;
    };
    employees: ReviewEmployeeRow[];
    past_missing_dates: string[];
    today: string;
};

type PeriodPreview = {
    id: number;
    code: string;
    start_date: string;
    end_date: string;
    pay_date: string | null;
};

type EditTarget = {
    employee: ReviewEmployeeRow['employee'];
    day: ReviewDay;
};

type RejectTarget =
    | { kind: 'dtr'; dtrId: number; employeeName: string; date: string }
    | { kind: 'request'; requestKind: 'attendance' | 'leave'; requestId: number; employeeName: string; label: string };

const REQUEST_TYPE_LABEL: Record<string, string> = {
    correction: 'Time correction',
    overtime: 'Overtime',
    official_business: 'Official business',
    undertime: 'Undertime',
    schedule_change: 'Schedule change',
    absence_notice: 'Absence notice',
};

export function TimesheetReviewDialog({
    period,
    open,
    onOpenChange,
    onProceed,
    proceeding = false,
    proceedLabel,
}: {
    period: PeriodPreview | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onProceed: (periodId: number) => void;
    proceeding?: boolean;
    proceedLabel?: string;
}) {
    const { auth } = usePage<SharedData>().props;
    const canManageAttendance = hasAnyPermission(auth, ['attendance.manage']);
    const canViewAttendance = hasAnyPermission(auth, ['attendance.view', 'attendance.manage']);
    const canApproveRequests = hasAnyPermission(auth, ['requests.approve']);

    const [data, setData] = React.useState<TimesheetReviewPayload | null>(null);
    const [loading, setLoading] = React.useState(false);
    const [loadError, setLoadError] = React.useState<string | null>(null);
    const [filter, setFilter] = React.useState<'all' | 'attention' | 'ready'>('all');
    const [query, setQuery] = React.useState('');
    const [expanded, setExpanded] = React.useState<Record<number, boolean>>({});
    const [busyKey, setBusyKey] = React.useState<string | null>(null);
    const [actionError, setActionError] = React.useState<string | null>(null);
    const [editTarget, setEditTarget] = React.useState<EditTarget | null>(null);
    const [rejectTarget, setRejectTarget] = React.useState<RejectTarget | null>(null);

    const periodId = period?.id ?? null;

    const loadReview = React.useCallback(async (id: number, { preserveExpanded = true } = {}) => {
        setLoading(true);
        setLoadError(null);
        try {
            const res = await fetch(`${PAYROLL_URL}/periods/${id}/timesheet-review`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!res.ok) {
                throw new Error(res.status === 403 ? 'You do not have permission to review timesheets for this period.' : 'Could not load timesheet review.');
            }
            const json = (await res.json()) as TimesheetReviewPayload;
            setData(json);
            if (!preserveExpanded) {
                // Auto-expand the first employee needing attention when opening, if there is one.
                const firstIssue = json.employees.find((e) => e.status === 'needs_attention');
                setExpanded(firstIssue ? { [firstIssue.employee.id]: true } : {});
            }
        } catch (err) {
            setLoadError(err instanceof Error ? err.message : 'Could not load timesheet review.');
        } finally {
            setLoading(false);
        }
    }, []);

    React.useEffect(() => {
        if (open && periodId !== null) {
            setFilter('all');
            setQuery('');
            setActionError(null);
            setData(null);
            void loadReview(periodId, { preserveExpanded: false });
        }
    }, [open, periodId, loadReview]);

    const runAction = (key: string, url: string, payload: Record<string, unknown> = {}, onDone?: () => void) => {
        if (periodId === null) return;
        setBusyKey(key);
        setActionError(null);
        router.post(url, payload as never, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                onDone?.();
                void loadReview(periodId, { preserveExpanded: true });
            },
            onError: (errors) => {
                const first = Object.values(errors).find((v) => typeof v === 'string');
                setActionError(first ?? 'Could not complete that action. Check the record and try again.');
            },
            onFinish: () => setBusyKey(null),
        });
    };

    const summary = data?.summary;
    const employees = data?.employees ?? [];

    const filteredEmployees = React.useMemo(() => {
        const needle = query.trim().toLowerCase();
        return employees.filter((row) => {
            if (filter === 'attention' && row.status === 'ready') return false;
            if (filter === 'ready' && row.status !== 'ready') return false;
            if (!needle) return true;
            return `${row.employee.name} ${row.employee.employee_code} ${row.employee.position ?? ''}`.toLowerCase().includes(needle);
        });
    }, [employees, filter, query]);

    const attentionCount = React.useMemo(() => employees.filter((e) => e.status !== 'ready').length, [employees]);
    const readyCount = React.useMemo(() => employees.filter((e) => e.status === 'ready').length, [employees]);

    const toggleExpand = (employeeId: number) => {
        setExpanded((prev) => ({ ...prev, [employeeId]: !prev[employeeId] }));
    };

    const approveAllReady = () => {
        if (!data || employees.length === 0) return;
        runAction('approve-all', '/employee-management/attendance/approve-bulk', {
            date_from: data.period.start_date,
            date_to: data.period.end_date,
            employee_ids: employees.map((e) => e.employee.id),
        });
    };

    const approveEmployeeReady = (employeeId: number) => {
        if (!data) return;
        runAction(`approve-emp-${employeeId}`, '/employee-management/attendance/approve-bulk', {
            date_from: data.period.start_date,
            date_to: data.period.end_date,
            employee_ids: [employeeId],
        });
    };

    const closeAllPastMissing = () => {
        if (!data) return;
        runAction('close-missing', `${PAYROLL_URL}/periods/${data.period.id}/close-missing-days`);
    };

    const approveDay = (dtrId: number) => {
        runAction(`approve-dtr-${dtrId}`, `/employee-management/attendance/${dtrId}/approve`);
    };

    const reopenDay = (dtrId: number) => {
        runAction(`reopen-dtr-${dtrId}`, `/employee-management/attendance/${dtrId}/reopen`);
    };

    const closeSingleDay = (date: string) => {
        runAction(`close-day-${date}`, '/employee-management/attendance/daily-close', { date });
    };

    const approvePendingRequest = (item: PendingRequestItem) => {
        const url =
            item.kind === 'leave'
                ? `/employee-management/requests/leave/${item.id}/review`
                : `/employee-management/requests/attendance/${item.id}/review`;
        runAction(`req-${item.kind}-${item.id}`, url, { decision: 'approved' });
    };

    const displayPeriod = data?.period ?? period;
    const blockingTotal = summary ? summary.open + summary.incomplete + summary.missing_days : 0;

    return (
        <>
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="flex max-h-[92vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-5xl">
                    {/* Sticky Header */}
                    <DialogHeader className="shrink-0 border-b px-6 py-4">
                        <div className="flex flex-wrap items-start justify-between gap-3 pr-8">
                            <div className="space-y-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <DialogTitle className="text-lg">Review &amp; resolve timesheets</DialogTitle>
                                    {displayPeriod && (
                                        <span className="rounded bg-muted px-2 py-0.5 font-mono text-xs text-muted-foreground">
                                            {displayPeriod.code}
                                        </span>
                                    )}
                                    {summary && (
                                        <Badge variant="outline" className={summary.is_ready ? TONE.emerald : TONE.amber}>
                                            {summary.is_ready ? (
                                                <>
                                                    <CheckCircle2 className="mr-1 size-3" /> All ready
                                                </>
                                            ) : (
                                                <>
                                                    <AlertTriangle className="mr-1 size-3" /> {summary.employees_with_issues} need
                                                    {summary.employees_with_issues === 1 ? 's' : ''} attention
                                                </>
                                            )}
                                        </Badge>
                                    )}
                                </div>
                                <DialogDescription>
                                    {displayPeriod ? (
                                        <>
                                            Cut-off {fmtRange(displayPeriod.start_date, displayPeriod.end_date)}
                                            {displayPeriod.pay_date &&
                                                ` · Pay day ${fmtDate(displayPeriod.pay_date, { month: 'short', day: 'numeric', year: 'numeric' })}`}
                                            {summary && ` · ${summary.employees} employee${summary.employees === 1 ? '' : 's'}`}
                                        </>
                                    ) : (
                                        'Verify employee time records before generating payroll.'
                                    )}
                                </DialogDescription>
                            </div>
                            <div className="flex items-center gap-2">
                                {canViewAttendance && displayPeriod && (
                                    <Button variant="outline" size="sm" asChild>
                                        <Link
                                            href={`/employee-management/attendance?view=timesheets&date_from=${displayPeriod.start_date}&date_to=${displayPeriod.end_date}`}
                                        >
                                            Time &amp; Attendance <ExternalLink className="size-3.5" />
                                        </Link>
                                    </Button>
                                )}
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                    disabled={loading || periodId === null}
                                    onClick={() => periodId !== null && void loadReview(periodId, { preserveExpanded: true })}
                                    title="Refresh timesheets"
                                    aria-label="Refresh timesheets"
                                >
                                    <RefreshCw className={cn('size-4', loading && 'animate-spin')} />
                                </Button>
                            </div>
                        </div>
                    </DialogHeader>

                    {/* Scrollable Body */}
                    <div className="flex-1 space-y-4 overflow-y-auto px-6 py-4">
                        {loading && !data ? (
                            <div className="flex flex-col items-center justify-center gap-3 py-16 text-muted-foreground">
                                <Loader2 className="size-6 animate-spin" />
                                <p className="text-sm">Checking employee timesheets for this cut-off…</p>
                            </div>
                        ) : loadError ? (
                            <div className="flex flex-col items-center justify-center gap-3 rounded-lg border border-rose-200 bg-rose-50/50 px-6 py-10 text-center dark:border-rose-900 dark:bg-rose-950/20">
                                <AlertCircle className="size-6 text-rose-600 dark:text-rose-400" />
                                <p className="text-sm font-medium text-rose-800 dark:text-rose-200">{loadError}</p>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => periodId !== null && void loadReview(periodId, { preserveExpanded: false })}
                                >
                                    Try again
                                </Button>
                            </div>
                        ) : data && summary ? (
                            <>
                                {/* KPI Summary Strip */}
                                <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-5">
                                    <SummaryTile
                                        label="Ready"
                                        value={`${summary.ready_employees}/${summary.employees}`}
                                        hint={`${summary.total_regular_hours}h reg${summary.total_ot_hours > 0 ? ` · ${summary.total_ot_hours}h OT` : ''}`}
                                        tone={summary.employees_with_issues === 0 ? 'emerald' : 'slate'}
                                    />
                                    <SummaryTile
                                        label="Pending approval"
                                        value={String(summary.open)}
                                        hint={
                                            summary.ready_to_approve > 0
                                                ? `${summary.ready_to_approve} ready to approve`
                                                : summary.open === 0
                                                  ? 'All decided'
                                                  : 'Needs fix or review'
                                        }
                                        tone={summary.open > 0 ? 'amber' : 'emerald'}
                                    />
                                    <SummaryTile
                                        label="Missing punches"
                                        value={String(summary.incomplete)}
                                        hint={summary.incomplete > 0 ? 'Edit times or reject' : 'None'}
                                        tone={summary.incomplete > 0 ? 'rose' : 'emerald'}
                                    />
                                    <SummaryTile
                                        label="Missing days"
                                        value={String(summary.missing_days)}
                                        hint={
                                            summary.past_missing_days > 0
                                                ? `${summary.past_missing_days} past day${summary.past_missing_days === 1 ? '' : 's'} to close`
                                                : summary.missing_days > 0
                                                  ? 'Cut-off still open'
                                                  : 'All working days recorded'
                                        }
                                        tone={summary.missing_days > 0 ? 'rose' : 'emerald'}
                                    />
                                    <SummaryTile
                                        label="Pending requests"
                                        value={String(summary.pending_requests)}
                                        hint={summary.pending_requests > 0 ? 'Leave, OT, corrections' : 'None pending'}
                                        tone={summary.pending_requests > 0 ? 'violet' : 'emerald'}
                                    />
                                </div>

                                {actionError && (
                                    <div className="flex items-start justify-between gap-2 rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200">
                                        <span className="flex items-start gap-2">
                                            <AlertCircle className="mt-0.5 size-3.5 shrink-0" />
                                            {actionError}
                                        </span>
                                        <button
                                            type="button"
                                            className="text-rose-600 hover:text-rose-900 dark:text-rose-300"
                                            onClick={() => setActionError(null)}
                                            aria-label="Dismiss error"
                                        >
                                            <X className="size-3.5" />
                                        </button>
                                    </div>
                                )}

                                {/* Bulk Resolution Toolbar or Read-Only Note */}
                                {!canManageAttendance && !summary.is_ready && (
                                    <div className="flex items-start gap-2.5 rounded-lg border border-amber-300/80 bg-amber-50/70 px-3.5 py-2.5 text-xs text-amber-900 dark:border-amber-800/80 dark:bg-amber-950/30 dark:text-amber-200">
                                        <ShieldAlert className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                        <div>
                                            <p className="font-medium">Read-only timesheet review</p>
                                            <p className="mt-0.5 text-amber-800/90 dark:text-amber-200/80">
                                                Resolving and approving time records requires Time &amp; Attendance management permission. Ask an
                                                owner or timekeeper to resolve the highlighted items, or proceed now to compute a draft preview.
                                            </p>
                                        </div>
                                    </div>
                                )}

                                {canManageAttendance && (summary.ready_to_approve > 0 || summary.past_missing_days > 0 || summary.pending_requests > 0) && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border bg-muted/30 px-3.5 py-2.5">
                                        <span className="text-xs font-medium text-muted-foreground">Quick resolution actions</span>
                                        <div className="flex flex-wrap items-center gap-2">
                                            {summary.ready_to_approve > 0 && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    disabled={busyKey !== null}
                                                    onClick={approveAllReady}
                                                >
                                                    {busyKey === 'approve-all' ? (
                                                        <Loader2 className="size-3.5 animate-spin" />
                                                    ) : (
                                                        <CheckCheck className="size-3.5" />
                                                    )}
                                                    Approve all ready ({summary.ready_to_approve})
                                                </Button>
                                            )}
                                            {summary.past_missing_days > 0 && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={busyKey !== null}
                                                    onClick={closeAllPastMissing}
                                                >
                                                    {busyKey === 'close-missing' ? (
                                                        <Loader2 className="size-3.5 animate-spin" />
                                                    ) : (
                                                        <CalendarCheck2 className="size-3.5" />
                                                    )}
                                                    Close {data.past_missing_dates.length} past missing day
                                                    {data.past_missing_dates.length === 1 ? '' : 's'}
                                                </Button>
                                            )}
                                            {summary.pending_requests > 0 && (
                                                <Button type="button" size="sm" variant="outline" asChild>
                                                    <Link href="/employee-management/requests">
                                                        Review requests ({summary.pending_requests}) <ExternalLink className="size-3" />
                                                    </Link>
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                )}

                                {/* Filter & Search */}
                                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                    <div className="inline-flex rounded-lg border bg-muted/40 p-0.5 text-xs">
                                        {(
                                            [
                                                ['all', `All (${employees.length})`],
                                                ['attention', `Needs attention (${attentionCount})`],
                                                ['ready', `Ready (${readyCount})`],
                                            ] as const
                                        ).map(([key, label]) => (
                                            <button
                                                key={key}
                                                type="button"
                                                onClick={() => setFilter(key)}
                                                className={cn(
                                                    'rounded-md px-2.5 py-1 font-medium transition-colors',
                                                    filter === key
                                                        ? 'bg-background text-foreground shadow-xs'
                                                        : 'text-muted-foreground hover:text-foreground',
                                                )}
                                            >
                                                {label}
                                            </button>
                                        ))}
                                    </div>
                                    <div className="relative w-full sm:w-64">
                                        <Search className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                                        <Input
                                            value={query}
                                            onChange={(e) => setQuery(e.target.value)}
                                            placeholder="Filter employees…"
                                            className="h-8 pl-8 text-xs"
                                        />
                                    </div>
                                </div>

                                {/* Employee List */}
                                {employees.length === 0 ? (
                                    <div className="rounded-lg border border-dashed px-6 py-12 text-center">
                                        <p className="text-sm font-medium">No eligible employees for this cut-off</p>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            Active employees employed during {fmtRange(data.period.start_date, data.period.end_date)} will appear here.
                                        </p>
                                    </div>
                                ) : filteredEmployees.length === 0 ? (
                                    <div className="rounded-lg border border-dashed px-6 py-10 text-center text-xs text-muted-foreground">
                                        No employees match this filter.
                                    </div>
                                ) : (
                                    <div className="divide-y rounded-lg border">
                                        {filteredEmployees.map((row) => {
                                            const isOpen = !!expanded[row.employee.id];
                                            return (
                                                <div key={row.employee.id} className="bg-card">
                                                    <div
                                                        role="button"
                                                        tabIndex={0}
                                                        onClick={() => toggleExpand(row.employee.id)}
                                                        onKeyDown={(e) => {
                                                            if (e.key === 'Enter' || e.key === ' ') {
                                                                e.preventDefault();
                                                                toggleExpand(row.employee.id);
                                                            }
                                                        }}
                                                        className="flex cursor-pointer flex-col gap-2.5 px-4 py-3 transition-colors hover:bg-muted/30 sm:flex-row sm:items-center sm:justify-between"
                                                    >
                                                        <div className="flex min-w-0 items-center gap-3">
                                                            {isOpen ? (
                                                                <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                                                            ) : (
                                                                <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                                                            )}
                                                            <PersonAvatar
                                                                src={row.employee.avatar_url}
                                                                seed={row.employee.employee_code}
                                                                name={row.employee.name}
                                                                className="size-8 shrink-0"
                                                            />
                                                            <div className="min-w-0">
                                                                <div className="flex flex-wrap items-center gap-1.5">
                                                                    <span className="truncate text-sm font-medium">{row.employee.name}</span>
                                                                    <span className="font-mono text-[11px] text-muted-foreground">
                                                                        {row.employee.employee_code}
                                                                    </span>
                                                                    <Badge variant="outline" className="text-[10px] font-normal">
                                                                        {PAY_TYPE[row.employee.pay_type] ?? row.employee.pay_type}
                                                                    </Badge>
                                                                </div>
                                                                <p className="truncate text-xs text-muted-foreground">
                                                                    {row.employee.position ?? '—'} · {row.recorded_days}/{row.scheduled_days}d recorded ·{' '}
                                                                    {row.regular_hours}h
                                                                    {row.ot_hours > 0 && ` · ${row.ot_hours}h OT`}
                                                                    {row.tardiness_minutes > 0 && ` · ${row.tardiness_minutes}m late`}
                                                                </p>
                                                            </div>
                                                        </div>

                                                        <div className="flex flex-wrap items-center gap-1.5 pl-7 sm:justify-end sm:pl-0">
                                                            {row.status === 'ready' ? (
                                                                <Badge variant="outline" className={TONE.emerald}>
                                                                    <Check className="mr-1 size-3" />
                                                                    Ready ({row.approved + row.locked}d)
                                                                </Badge>
                                                            ) : (
                                                                <>
                                                                    {row.open > 0 && (
                                                                        <Badge variant="outline" className={TONE.amber}>
                                                                            {row.open} pending
                                                                        </Badge>
                                                                    )}
                                                                    {row.incomplete > 0 && (
                                                                        <Badge variant="outline" className={TONE.rose}>
                                                                            {row.incomplete} missing punch
                                                                        </Badge>
                                                                    )}
                                                                    {row.missing_days > 0 && (
                                                                        <Badge variant="outline" className={TONE.rose}>
                                                                            {row.missing_days} missing day{row.missing_days === 1 ? '' : 's'}
                                                                        </Badge>
                                                                    )}
                                                                    {row.pending_corrections > 0 && (
                                                                        <Badge variant="outline" className={TONE.sky}>
                                                                            {row.pending_corrections} correction
                                                                            {row.pending_corrections === 1 ? '' : 's'}
                                                                        </Badge>
                                                                    )}
                                                                    {row.pending_requests > 0 && (
                                                                        <Badge variant="outline" className={TONE.violet}>
                                                                            {row.pending_requests} request{row.pending_requests === 1 ? '' : 's'}
                                                                        </Badge>
                                                                    )}
                                                                </>
                                                            )}

                                                            {canManageAttendance && row.ready_to_approve > 0 && (
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="h-7 px-2 text-xs"
                                                                    disabled={busyKey !== null}
                                                                    onClick={(e) => {
                                                                        e.stopPropagation();
                                                                        approveEmployeeReady(row.employee.id);
                                                                    }}
                                                                >
                                                                    {busyKey === `approve-emp-${row.employee.id}` ? (
                                                                        <Loader2 className="size-3 animate-spin" />
                                                                    ) : (
                                                                        <Check className="size-3" />
                                                                    )}
                                                                    Approve ({row.ready_to_approve})
                                                                </Button>
                                                            )}
                                                        </div>
                                                    </div>

                                                    {isOpen && (
                                                        <div className="border-t bg-muted/20 px-4 py-3 space-y-3">
                                                            {/* Pending Requests Strip */}
                                                            {row.pending_items.length > 0 && (
                                                                <div className="rounded-md border border-violet-200 bg-violet-50/60 px-3 py-2 text-xs dark:border-violet-900 dark:bg-violet-950/25">
                                                                    <p className="mb-1.5 flex items-center gap-1.5 font-medium text-violet-900 dark:text-violet-200">
                                                                        <FileWarning className="size-3.5" />
                                                                        Pending requests in this cut-off
                                                                    </p>
                                                                    <ul className="space-y-1.5">
                                                                        {row.pending_items.map((item) => {
                                                                            const typeLabel = REQUEST_TYPE_LABEL[item.type] ?? item.type;
                                                                            const reqBusy = busyKey === `req-${item.kind}-${item.id}`;
                                                                            return (
                                                                                <li
                                                                                    key={`${item.kind}-${item.id}`}
                                                                                    className="flex flex-wrap items-center justify-between gap-2 rounded bg-background/80 px-2.5 py-1.5"
                                                                                >
                                                                                    <div className="min-w-0 flex-1">
                                                                                        <span className="font-medium">{typeLabel}</span>
                                                                                        <span className="mx-1.5 text-muted-foreground">·</span>
                                                                                        <span className="font-mono text-[11px] text-muted-foreground">
                                                                                            {item.date_label}
                                                                                        </span>
                                                                                        {item.reason && (
                                                                                            <span className="ml-1.5 text-muted-foreground">
                                                                                                — {item.reason}
                                                                                            </span>
                                                                                        )}
                                                                                    </div>
                                                                                    {canApproveRequests && item.type !== 'correction' && (
                                                                                        <div className="flex items-center gap-1">
                                                                                            <Button
                                                                                                type="button"
                                                                                                size="sm"
                                                                                                variant="outline"
                                                                                                className="h-6 px-2 text-[11px]"
                                                                                                disabled={busyKey !== null}
                                                                                                onClick={() => approvePendingRequest(item)}
                                                                                            >
                                                                                                {reqBusy ? (
                                                                                                    <Loader2 className="size-3 animate-spin" />
                                                                                                ) : (
                                                                                                    <Check className="size-3" />
                                                                                                )}
                                                                                                Approve
                                                                                            </Button>
                                                                                            <Button
                                                                                                type="button"
                                                                                                size="sm"
                                                                                                variant="ghost"
                                                                                                className="h-6 px-2 text-[11px] text-rose-600 hover:text-rose-700"
                                                                                                disabled={busyKey !== null}
                                                                                                onClick={() =>
                                                                                                    setRejectTarget({
                                                                                                        kind: 'request',
                                                                                                        requestKind: item.kind,
                                                                                                        requestId: item.id,
                                                                                                        employeeName: row.employee.name,
                                                                                                        label: `${typeLabel} (${item.date_label})`,
                                                                                                    })
                                                                                                }
                                                                                            >
                                                                                                Decline
                                                                                            </Button>
                                                                                        </div>
                                                                                    )}
                                                                                </li>
                                                                            );
                                                                        })}
                                                                    </ul>
                                                                </div>
                                                            )}

                                                            {/* Per-day Timesheet Table */}
                                                            {row.days.length === 0 ? (
                                                                <p className="text-xs text-muted-foreground">
                                                                    No working days scheduled in this period.
                                                                </p>
                                                            ) : (
                                                                <div className="overflow-x-auto rounded-md border bg-background">
                                                                    <table className="w-full text-xs">
                                                                        <thead>
                                                                            <tr className="border-b bg-muted/40 text-left text-[11px] text-muted-foreground">
                                                                                <th className="px-3 py-1.5 font-medium">Date</th>
                                                                                <th className="px-3 py-1.5 font-medium">Punches</th>
                                                                                <th className="px-3 py-1.5 font-medium">Hours</th>
                                                                                <th className="px-3 py-1.5 font-medium">Status</th>
                                                                                {canManageAttendance && (
                                                                                    <th className="px-3 py-1.5 text-right font-medium">Resolve</th>
                                                                                )}
                                                                            </tr>
                                                                        </thead>
                                                                        <tbody className="divide-y">
                                                                            {row.days.map((day) => {
                                                                                const attMeta = day.attendance_status
                                                                                    ? ATTENDANCE_STATUS[day.attendance_status]
                                                                                    : null;
                                                                                const dtrMeta = day.status ? RECORD_STATUS[day.status] : null;
                                                                                const isLocked = day.status === 'locked';
                                                                                const canApproveThisDay =
                                                                                    !!day.dtr_id &&
                                                                                    day.status === 'open' &&
                                                                                    (day.attendance_status !== 'incomplete' || !!day.pending_correction);

                                                                                return (
                                                                                    <tr
                                                                                        key={day.date}
                                                                                        className={cn(
                                                                                            day.is_missing || day.attendance_status === 'incomplete'
                                                                                                ? 'bg-rose-50/40 dark:bg-rose-950/15'
                                                                                                : day.status === 'open'
                                                                                                  ? 'bg-amber-50/30 dark:bg-amber-950/10'
                                                                                                  : '',
                                                                                        )}
                                                                                    >
                                                                                        <td className="whitespace-nowrap px-3 py-2 font-medium">
                                                                                            {fmtDate(day.date, {
                                                                                                weekday: 'short',
                                                                                                month: 'short',
                                                                                                day: 'numeric',
                                                                                            })}
                                                                                        </td>
                                                                                        <td className="px-3 py-2">
                                                                                            {day.is_missing ? (
                                                                                                <span className="text-rose-600 dark:text-rose-400">
                                                                                                    No time record
                                                                                                    {day.scheduled_in && day.scheduled_out && (
                                                                                                        <span className="ml-1.5 text-muted-foreground">
                                                                                                            (sched {fmtTime(day.scheduled_in)}–
                                                                                                            {fmtTime(day.scheduled_out)})
                                                                                                        </span>
                                                                                                    )}
                                                                                                </span>
                                                                                            ) : (
                                                                                                <div className="space-y-0.5">
                                                                                                    <div className="flex flex-wrap items-center gap-1.5 font-mono text-[11px]">
                                                                                                        <span>
                                                                                                            {fmtTime(day.time_in)} – {fmtTime(day.time_out)}
                                                                                                        </span>
                                                                                                        {(day.break_out || day.break_in) && (
                                                                                                            <span className="text-muted-foreground">
                                                                                                                (break {fmtTime(day.break_out)}–
                                                                                                                {fmtTime(day.break_in)})
                                                                                                            </span>
                                                                                                        )}
                                                                                                    </div>
                                                                                                    {day.pending_correction && (
                                                                                                        <p className="text-[11px] text-sky-700 dark:text-sky-400">
                                                                                                            Correction requested:{' '}
                                                                                                            {fmtTime(day.pending_correction.requested_time_in)}–
                                                                                                            {fmtTime(day.pending_correction.requested_time_out)}
                                                                                                            {day.pending_correction.reason
                                                                                                                ? ` (${day.pending_correction.reason})`
                                                                                                                : ''}
                                                                                                        </p>
                                                                                                    )}
                                                                                                </div>
                                                                                            )}
                                                                                        </td>
                                                                                        <td className="whitespace-nowrap px-3 py-2 font-mono text-[11px]">
                                                                                            {day.is_missing ? (
                                                                                                <span className="text-muted-foreground">—</span>
                                                                                            ) : (
                                                                                                <>
                                                                                                    {day.regular_hours}h
                                                                                                    {day.ot_hours_approved > 0 && (
                                                                                                        <span className="ml-1 text-emerald-600 dark:text-emerald-400">
                                                                                                            +{day.ot_hours_approved}h OT
                                                                                                        </span>
                                                                                                    )}
                                                                                                    {day.tardiness_minutes > 0 && (
                                                                                                        <span className="ml-1 text-amber-600 dark:text-amber-400">
                                                                                                            ({day.tardiness_minutes}m late)
                                                                                                        </span>
                                                                                                    )}
                                                                                                </>
                                                                                            )}
                                                                                        </td>
                                                                                        <td className="whitespace-nowrap px-3 py-2">
                                                                                            <div className="flex flex-wrap items-center gap-1">
                                                                                                {day.is_missing ? (
                                                                                                    <Badge variant="outline" className={TONE.rose}>
                                                                                                        {day.is_past ? 'Unrecorded' : 'Not yet recorded'}
                                                                                                    </Badge>
                                                                                                ) : (
                                                                                                    <>
                                                                                                        {attMeta && (
                                                                                                            <Badge
                                                                                                                variant="outline"
                                                                                                                className={cn('text-[10px]', TONE[attMeta.tone])}
                                                                                                            >
                                                                                                                {attMeta.label}
                                                                                                            </Badge>
                                                                                                        )}
                                                                                                        {dtrMeta && (
                                                                                                            <Badge
                                                                                                                variant="outline"
                                                                                                                className={cn('text-[10px]', TONE[dtrMeta.tone])}
                                                                                                            >
                                                                                                                {dtrMeta.label}
                                                                                                            </Badge>
                                                                                                        )}
                                                                                                    </>
                                                                                                )}
                                                                                            </div>
                                                                                        </td>
                                                                                        {canManageAttendance && (
                                                                                            <td className="whitespace-nowrap px-3 py-2 text-right">
                                                                                                <div className="inline-flex items-center justify-end gap-1">
                                                                                                    {day.is_missing ? (
                                                                                                        <>
                                                                                                            {day.is_today_or_past && (
                                                                                                                <Button
                                                                                                                    type="button"
                                                                                                                    size="sm"
                                                                                                                    variant="outline"
                                                                                                                    className="h-6 px-2 text-[11px]"
                                                                                                                    disabled={busyKey !== null}
                                                                                                                    onClick={() =>
                                                                                                                        setEditTarget({
                                                                                                                            employee: row.employee,
                                                                                                                            day,
                                                                                                                        })
                                                                                                                    }
                                                                                                                >
                                                                                                                    <Plus className="size-3" /> Add record
                                                                                                                </Button>
                                                                                                            )}
                                                                                                            {day.is_past && (
                                                                                                                <Button
                                                                                                                    type="button"
                                                                                                                    size="sm"
                                                                                                                    variant="ghost"
                                                                                                                    className="h-6 px-2 text-[11px]"
                                                                                                                    disabled={busyKey !== null}
                                                                                                                    onClick={() => closeSingleDay(day.date)}
                                                                                                                >
                                                                                                                    {busyKey === `close-day-${day.date}` ? (
                                                                                                                        <Loader2 className="size-3 animate-spin" />
                                                                                                                    ) : (
                                                                                                                        <CalendarCheck2 className="size-3" />
                                                                                                                    )}
                                                                                                                    Close day
                                                                                                                </Button>
                                                                                                            )}
                                                                                                        </>
                                                                                                    ) : isLocked ? (
                                                                                                        <span className="text-[11px] text-muted-foreground">
                                                                                                            Locked
                                                                                                        </span>
                                                                                                    ) : (
                                                                                                        <>
                                                                                                            {canApproveThisDay && day.dtr_id && (
                                                                                                                <Button
                                                                                                                    type="button"
                                                                                                                    size="sm"
                                                                                                                    variant="outline"
                                                                                                                    className="h-6 border-emerald-300 px-2 text-[11px] text-emerald-700 hover:bg-emerald-50 dark:border-emerald-800 dark:text-emerald-400"
                                                                                                                    disabled={busyKey !== null}
                                                                                                                    onClick={() => approveDay(day.dtr_id!)}
                                                                                                                >
                                                                                                                    {busyKey === `approve-dtr-${day.dtr_id}` ? (
                                                                                                                        <Loader2 className="size-3 animate-spin" />
                                                                                                                    ) : (
                                                                                                                        <Check className="size-3" />
                                                                                                                    )}
                                                                                                                    {day.pending_correction
                                                                                                                        ? 'Apply & approve'
                                                                                                                        : 'Approve'}
                                                                                                                </Button>
                                                                                                            )}
                                                                                                            {day.is_today_or_past && (
                                                                                                                <Button
                                                                                                                    type="button"
                                                                                                                    size="sm"
                                                                                                                    variant="ghost"
                                                                                                                    className="h-6 px-2 text-[11px]"
                                                                                                                    disabled={busyKey !== null}
                                                                                                                    onClick={() =>
                                                                                                                        setEditTarget({
                                                                                                                            employee: row.employee,
                                                                                                                            day,
                                                                                                                        })
                                                                                                                    }
                                                                                                                >
                                                                                                                    <Pencil className="size-3" /> Edit
                                                                                                                </Button>
                                                                                                            )}
                                                                                                            {day.status === 'open' && day.dtr_id && (
                                                                                                                <Button
                                                                                                                    type="button"
                                                                                                                    size="sm"
                                                                                                                    variant="ghost"
                                                                                                                    className="h-6 px-2 text-[11px] text-rose-600 hover:text-rose-700"
                                                                                                                    disabled={busyKey !== null}
                                                                                                                    onClick={() =>
                                                                                                                        setRejectTarget({
                                                                                                                            kind: 'dtr',
                                                                                                                            dtrId: day.dtr_id!,
                                                                                                                            employeeName: row.employee.name,
                                                                                                                            date: day.date,
                                                                                                                        })
                                                                                                                    }
                                                                                                                >
                                                                                                                    Reject
                                                                                                                </Button>
                                                                                                            )}
                                                                                                            {day.status === 'rejected' && day.dtr_id && (
                                                                                                                <Button
                                                                                                                    type="button"
                                                                                                                    size="sm"
                                                                                                                    variant="ghost"
                                                                                                                    className="h-6 px-2 text-[11px]"
                                                                                                                    disabled={busyKey !== null}
                                                                                                                    onClick={() => reopenDay(day.dtr_id!)}
                                                                                                                >
                                                                                                                    <RotateCcw className="size-3" /> Reopen
                                                                                                                </Button>
                                                                                                            )}
                                                                                                        </>
                                                                                                    )}
                                                                                                </div>
                                                                                            </td>
                                                                                        )}
                                                                                    </tr>
                                                                                );
                                                                            })}
                                                                        </tbody>
                                                                    </table>
                                                                </div>
                                                            )}
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </>
                        ) : null}
                    </div>

                    {/* Sticky Footer */}
                    <DialogFooter className="shrink-0 flex-col gap-3 border-t bg-muted/20 px-6 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-start gap-2 text-xs">
                            {summary ? (
                                summary.is_ready ? (
                                    <>
                                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                        <span className="text-emerald-800 dark:text-emerald-300">
                                            All employee timesheets are complete and approved. Ready to generate payroll.
                                            {summary.pending_requests > 0 &&
                                                ` (${summary.pending_requests} pending request${summary.pending_requests === 1 ? '' : 's'} to keep in mind.)`}
                                        </span>
                                    </>
                                ) : (
                                    <>
                                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                        <span className="text-muted-foreground">
                                            <strong className="font-medium text-foreground">{blockingTotal} unresolved item{blockingTotal === 1 ? '' : 's'}</strong>{' '}
                                            across {summary.employees_with_issues} employee{summary.employees_with_issues === 1 ? '' : 's'}. You can still
                                            generate a draft now, but payroll approval requires all timesheets resolved.
                                        </span>
                                    </>
                                )
                            ) : (
                                <span className="text-muted-foreground">Review employee timesheets before computing payroll.</span>
                            )}
                        </div>

                        <div className="flex shrink-0 items-center justify-end gap-2">
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={proceeding}>
                                Cancel
                            </Button>
                            <Button
                                type="button"
                                disabled={proceeding || loading || periodId === null || !!loadError}
                                onClick={() => periodId !== null && onProceed(periodId)}
                            >
                                {proceeding ? (
                                    <Loader2 className="size-4 animate-spin" />
                                ) : (
                                    <ArrowRight className="size-4" />
                                )}
                                {proceedLabel ??
                                    (summary?.is_ready
                                        ? 'Proceed to compute payroll'
                                        : data?.period.cutoff_open
                                          ? 'Compute draft preview'
                                          : 'Compute draft anyway')}
                            </Button>
                        </div>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Nested Edit / Add Time Record Dialog */}
            <EditTimeRecordDialog
                target={editTarget}
                busy={busyKey === 'save-record'}
                onClose={() => setEditTarget(null)}
                onSave={(payload) => {
                    runAction('save-record', '/employee-management/attendance/punch', payload, () => setEditTarget(null));
                }}
            />

            {/* Nested Reject / Decline Dialog */}
            <RejectReasonDialog
                target={rejectTarget}
                busy={busyKey === 'reject-target'}
                onClose={() => setRejectTarget(null)}
                onConfirm={(remarks) => {
                    if (!rejectTarget) return;
                    if (rejectTarget.kind === 'dtr') {
                        runAction(
                            'reject-target',
                            `/employee-management/attendance/${rejectTarget.dtrId}/reject`,
                            { remarks },
                            () => setRejectTarget(null),
                        );
                    } else {
                        const url =
                            rejectTarget.requestKind === 'leave'
                                ? `/employee-management/requests/leave/${rejectTarget.requestId}/review`
                                : `/employee-management/requests/attendance/${rejectTarget.requestId}/review`;
                        runAction(
                            'reject-target',
                            url,
                            { decision: 'declined', remarks },
                            () => setRejectTarget(null),
                        );
                    }
                }}
            />
        </>
    );
}

function SummaryTile({
    label,
    value,
    hint,
    tone,
}: {
    label: string;
    value: string;
    hint?: string;
    tone: 'emerald' | 'amber' | 'rose' | 'violet' | 'slate';
}) {
    const valueTone = {
        emerald: 'text-emerald-700 dark:text-emerald-400',
        amber: 'text-amber-700 dark:text-amber-400',
        rose: 'text-rose-700 dark:text-rose-400',
        violet: 'text-violet-700 dark:text-violet-400',
        slate: 'text-foreground',
    }[tone];

    return (
        <div className="rounded-lg border bg-card px-3 py-2.5">
            <p className="text-[11px] font-medium text-muted-foreground">{label}</p>
            <p className={cn('mt-0.5 font-mono text-lg font-semibold tabular-nums', valueTone)}>{value}</p>
            {hint && <p className="truncate text-[11px] text-muted-foreground">{hint}</p>}
        </div>
    );
}

function EditTimeRecordDialog({
    target,
    busy,
    onClose,
    onSave,
}: {
    target: EditTarget | null;
    busy: boolean;
    onClose: () => void;
    onSave: (payload: {
        employee_id: number;
        work_date: string;
        time_in: string | null;
        break_out: string | null;
        break_in: string | null;
        time_out: string | null;
        notes: string;
    }) => void;
}) {
    const [timeIn, setTimeIn] = React.useState('');
    const [breakOut, setBreakOut] = React.useState('');
    const [breakIn, setBreakIn] = React.useState('');
    const [timeOut, setTimeOut] = React.useState('');
    const [notes, setNotes] = React.useState('');
    const [error, setError] = React.useState<string | null>(null);

    React.useEffect(() => {
        if (!target) return;
        const { day } = target;
        setTimeIn(day.time_in ?? day.scheduled_in ?? '');
        setBreakOut(day.break_out ?? '');
        setBreakIn(day.break_in ?? '');
        setTimeOut(day.time_out ?? day.scheduled_out ?? '');
        setNotes('');
        setError(null);
    }, [target]);

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!target) return;
        if (breakOut && !breakIn) {
            setError('Enter the break-in time to match the break-out.');
            return;
        }
        if (!notes.trim()) {
            setError('Give a reason for the manual entry — it is saved to the audit trail.');
            return;
        }
        setError(null);
        onSave({
            employee_id: target.employee.id,
            work_date: target.day.date,
            time_in: timeIn || null,
            break_out: breakOut || null,
            break_in: breakIn || null,
            time_out: timeOut || null,
            notes: notes.trim(),
        });
    };

    return (
        <Dialog open={target !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-2xl">
                {target && (
                    <form onSubmit={handleSubmit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <Clock className="size-4 text-muted-foreground" />
                                {target.day.is_missing ? 'Add time record' : 'Edit time record'}
                            </DialogTitle>
                            <DialogDescription>
                                {target.employee.name} ({target.employee.employee_code}) ·{' '}
                                {fmtDate(target.day.date, { weekday: 'long', month: 'short', day: 'numeric', year: 'numeric' })}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <div className="space-y-1.5">
                                <Label className="text-xs">Check-in</Label>
                                <TimePicker value={timeIn} onChange={setTimeIn} placeholder="Check-in" />
                            </div>
                            <div className="space-y-1.5">
                                <Label className="text-xs">Break out</Label>
                                <TimePicker value={breakOut} onChange={setBreakOut} placeholder="Optional" />
                            </div>
                            <div className="space-y-1.5">
                                <Label className="text-xs">Break in</Label>
                                <TimePicker value={breakIn} onChange={setBreakIn} placeholder="Optional" />
                            </div>
                            <div className="space-y-1.5">
                                <Label className="text-xs">Check-out</Label>
                                <TimePicker value={timeOut} onChange={setTimeOut} placeholder="Check-out" />
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label className="text-xs">Reason</Label>
                            <Textarea
                                rows={2}
                                value={notes}
                                onChange={(e) => setNotes(e.target.value)}
                                placeholder="e.g. Forgot to clock out — verified before payroll"
                            />
                            <p className="text-[11px] text-muted-foreground">
                                Saved to the record’s audit notes. You can approve the day right after saving.
                            </p>
                        </div>

                        {error && <p className="text-xs text-rose-600 dark:text-rose-400">{error}</p>}

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={onClose} disabled={busy}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={busy}>
                                {busy && <Loader2 className="size-4 animate-spin" />}
                                Save record
                            </Button>
                        </DialogFooter>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

function RejectReasonDialog({
    target,
    busy,
    onClose,
    onConfirm,
}: {
    target: RejectTarget | null;
    busy: boolean;
    onClose: () => void;
    onConfirm: (remarks: string) => void;
}) {
    const [remarks, setRemarks] = React.useState('');

    React.useEffect(() => {
        if (target) setRemarks('');
    }, [target]);

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!remarks.trim()) return;
        onConfirm(remarks.trim());
    };

    return (
        <Dialog open={target !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-md">
                {target && (
                    <form onSubmit={handleSubmit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>{target.kind === 'dtr' ? 'Reject time record?' : 'Decline request?'}</DialogTitle>
                            <DialogDescription>
                                {target.kind === 'dtr'
                                    ? `${target.employeeName} · ${fmtDate(target.date, { month: 'short', day: 'numeric', year: 'numeric' })}. A rejected day is not credited in payroll.`
                                    : `${target.employeeName} · ${target.label}.`}
                            </DialogDescription>
                        </DialogHeader>
                        <div className="space-y-1.5">
                            <Label className="text-xs">Reason</Label>
                            <Textarea
                                rows={3}
                                value={remarks}
                                onChange={(e) => setRemarks(e.target.value)}
                                placeholder="Explain why this is being rejected…"
                                required
                            />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={onClose} disabled={busy}>
                                Cancel
                            </Button>
                            <Button type="submit" variant="destructive" disabled={busy || !remarks.trim()}>
                                {busy && <Loader2 className="size-4 animate-spin" />}
                                {target.kind === 'dtr' ? 'Reject day' : 'Decline request'}
                            </Button>
                        </DialogFooter>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}
