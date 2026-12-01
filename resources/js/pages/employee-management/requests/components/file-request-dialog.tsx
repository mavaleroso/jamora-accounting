import { useConfirm } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { TimePicker } from '@/components/ui/time-picker';
import { describeOvertime, type OvertimePolicy } from '@/lib/overtime-policy';
import { cn } from '@/lib/utils';
import { useForm } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, CalendarRange, Clock, Info, Loader2, Minus, Paperclip, Plus, Trash2, Upload, X } from 'lucide-react';
import * as React from 'react';
import {
    fmtDate,
    fmtDays,
    fullName,
    KINDS,
    leaveTypesFor,
    REQUESTS_URL,
    TONE,
    type Balance,
    type Kind,
    type LeaveEligibility,
    type LeaveTypeOption,
    type Person,
} from '../lib';
import { KindTile } from './kind-tile';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Preselected request type; null opens the catalogue. */
    kind: Kind | null;
    kinds: Kind[];
    leaveTypes: LeaveTypeOption[];
    /** Signed-in employee, if any (files for themselves by default). */
    self: (Person & LeaveEligibility) | null;
    balances: Balance[];
    /** Employees HR may file for, per request source. Empty = self only. */
    onBehalf: { leave: boolean; attendance: boolean };
    employees: (Person & LeaveEligibility)[];
    today: string;
    /** When approved overtime counts, explained on the overtime form. */
    overtimePolicy: OvertimePolicy;
    /** Pre-fills the request's date(s), e.g. when opened from My Schedule for a specific day. */
    initialDate?: string;
};

export function FileRequestDialog(props: Props) {
    const { open, onOpenChange } = props;
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[92vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-4xl">
                {open && <FileRequestBody {...props} onDone={() => onOpenChange(false)} />}
            </DialogContent>
        </Dialog>
    );
}

function FileRequestBody({ kind: initialKind, kinds, onDone, ...rest }: Props & { onDone: () => void }) {
    const [kind, setKind] = React.useState<Kind | null>(initialKind);

    if (!kind) {
        return (
            <>
                <DialogHeader className="border-b px-6 py-4">
                    <DialogTitle>What do you need?</DialogTitle>
                    <DialogDescription>Pick a request type to get started. You can track its approval under My requests.</DialogDescription>
                </DialogHeader>
                <div className="flex-1 overflow-y-auto px-6 py-5">
                    <div className="grid gap-3 sm:grid-cols-2">
                        {kinds.map((k) => (
                            <KindTile key={k} kind={k} onClick={() => setKind(k)} />
                        ))}
                    </div>
                </div>
            </>
        );
    }

    return <RequestForm {...rest} kind={kind} onBack={initialKind ? undefined : () => setKind(null)} onDone={onDone} />;
}

function Field({
    label,
    error,
    hint,
    children,
    className,
}: {
    label: string;
    error?: string;
    hint?: React.ReactNode;
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('space-y-1.5', className)}>
            <Label className="text-xs font-medium">{label}</Label>
            {children}
            {error ? <InputError message={error} /> : hint ? <p className="text-muted-foreground text-[11px]">{hint}</p> : null}
        </div>
    );
}

/** A PDF or photo to back a request (medical certificate, travel order...), up to 5 MB. */
function AttachmentField({
    label,
    hint,
    file,
    error,
    onChange,
    className,
}: {
    label: string;
    hint: string;
    file: File | null;
    error?: string;
    onChange: (file: File | null) => void;
    className?: string;
}) {
    const inputRef = React.useRef<HTMLInputElement | null>(null);
    const sizeLabel = file
        ? file.size >= 1024 * 1024
            ? `${(file.size / (1024 * 1024)).toFixed(1)} MB`
            : `${Math.max(1, Math.round(file.size / 1024))} KB`
        : null;

    return (
        <Field label={label} error={error} hint={hint} className={className}>
            {file ? (
                <div className="bg-muted/30 flex items-center justify-between gap-2 rounded-lg border px-3 py-2.5 text-sm">
                    <div className="flex min-w-0 items-center gap-2">
                        <Paperclip className="text-primary size-4 shrink-0" />
                        <div className="min-w-0">
                            <p className="truncate font-medium">{file.name}</p>
                            {sizeLabel && <p className="text-muted-foreground text-[11px]">{sizeLabel}</p>}
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="text-muted-foreground hover:text-destructive size-7 shrink-0"
                        onClick={() => {
                            onChange(null);
                            if (inputRef.current) inputRef.current.value = '';
                        }}
                        aria-label="Remove attached file"
                    >
                        <X className="size-4" />
                    </Button>
                </div>
            ) : (
                <label className="text-muted-foreground hover:border-primary/40 hover:bg-muted/40 flex min-h-[82px] cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border border-dashed px-3 py-3 text-center text-xs transition-colors">
                    <Upload className="size-4" />
                    <span className="text-foreground font-medium">Attach a file</span>
                    <span className="text-[11px]">PDF or photo, up to 5 MB</span>
                    <input
                        ref={inputRef}
                        type="file"
                        className="sr-only"
                        accept=".pdf,.jpg,.jpeg,.png,.webp,.heic"
                        onChange={(e) => onChange(e.target.files?.[0] ?? null)}
                    />
                </label>
            )}
        </Field>
    );
}

/** "2026-10-20" + 5 days -> "2026-10-25" (dates as typed, no time zone shift). */
const addDays = (iso: string, days: number) => {
    const [y, m, d] = iso.split('-').map(Number);
    const date = new Date(Date.UTC(y, m - 1, d + days));
    return date.toISOString().slice(0, 10);
};

const daysBetween = (from: string, to: string) => {
    if (!from || !to || to < from) return 0;
    return Math.round((new Date(to).getTime() - new Date(from).getTime()) / 86400000) + 1;
};

type LeaveDateRange = {
    start_date: string;
    end_date: string;
    half_day: '' | 'am' | 'pm';
};

/**
 * Request types that accept dynamic date ranges. Time correction stays single-day because
 * corrected punches (check-in / breaks / check-out) belong to one specific day's time record.
 */
const MULTI_DATE_KINDS = new Set<Kind>(['leave', 'overtime', 'official_business', 'absence_notice']);

/** Fields each request sends; everything else is left out of the payload. */
const FIELDS: Record<Kind, string[]> = {
    leave: ['leave_type_id', 'date_ranges', 'attachment'],
    overtime: ['date_ranges'],
    correction: ['work_date', 'requested_time_in', 'requested_break_out', 'requested_break_in', 'requested_time_out'],
    official_business: ['date_ranges', 'destination', 'attachment'],
    undertime: ['work_date', 'requested_time_out'],
    schedule_change: ['work_date', 'requested_rest_day', 'requested_time_in', 'requested_time_out'],
    absence_notice: ['date_ranges'],
};

const PLACEHOLDER: Record<Kind, string> = {
    leave: 'e.g. Family trip to Iloilo',
    overtime: 'e.g. Rush lens edging order due tomorrow morning',
    correction: 'e.g. Forgot to check out, left at 6:05 PM',
    official_business: 'e.g. Delivering frames to the Makati branch',
    undertime: 'e.g. Medical check-up at 4:00 PM',
    schedule_change: 'e.g. Swapping with Ana to cover the Saturday clinic',
    absence_notice: 'e.g. Fever since last night, will see a doctor this morning',
};

function RequestForm({
    kind,
    leaveTypes,
    self,
    balances,
    onBehalf,
    employees,
    today,
    overtimePolicy,
    initialDate,
    onBack,
    onDone,
}: Omit<Props, 'open' | 'onOpenChange' | 'kind' | 'kinds'> & { kind: Kind; onBack?: () => void; onDone: () => void }) {
    const meta = KINDS[kind];
    const canPick = (meta.source === 'leave' ? onBehalf.leave : onBehalf.attendance) && employees.length > 0;

    const firstDay = initialDate || today;
    const form = useForm({
        kind,
        employee_id: String(self?.id ?? ''),
        leave_type_id: '',
        date_ranges: [{ start_date: firstDay, end_date: firstDay, half_day: '' }] as LeaveDateRange[],
        attachment: null as File | null,
        work_date: firstDay,
        requested_time_in: '',
        requested_break_out: '',
        requested_break_in: '',
        requested_time_out: '',
        destination: '',
        requested_rest_day: false,
        reason: '',
    });
    const { data, setData, errors, processing } = form;
    const err = errors as Record<string, string | undefined>;

    const person = canPick ? (employees.find((e) => String(e.id) === data.employee_id) ?? null) : self;
    const forSelf = !!self && person?.id === self.id;
    const types = leaveTypesFor(person, leaveTypes);
    const type = types.find((t) => String(t.id) === data.leave_type_id) ?? null;
    const balance = forSelf && type ? balances.find((b) => b.leave_type_id === type.id) : undefined;
    const usesDateRanges = MULTI_DATE_KINDS.has(kind);
    const allowHalfDay = kind === 'leave' && type?.allow_half_day !== false;

    const rowSpan = (r: LeaveDateRange) => daysBetween(r.start_date, r.end_date);
    const rowDays = (r: LeaveDateRange) => {
        const cal = rowSpan(r);
        if (cal <= 0) return 0;
        return cal * (allowHalfDay && r.half_day ? 0.5 : 1);
    };

    const totalCalendarDays = data.date_ranges.reduce((sum, r) => sum + rowSpan(r), 0);
    const totalRequestedDays = Math.round(data.date_ranges.reduce((sum, r) => sum + rowDays(r), 0) * 10) / 10;

    // Longest contiguous calendar run across rows determines whether the long-leave notice applies.
    const longestConsecutive = React.useMemo(() => {
        const valid = data.date_ranges
            .filter((r) => r.start_date && r.end_date && r.end_date >= r.start_date)
            .slice()
            .sort((a, b) => a.start_date.localeCompare(b.start_date));
        let maxRun = 0;
        let runStart = '';
        let runEnd = '';
        for (const r of valid) {
            if (!runStart || r.start_date > addDays(runEnd, 1)) {
                runStart = r.start_date;
                runEnd = r.end_date;
            } else if (r.end_date > runEnd) {
                runEnd = r.end_date;
            }
            maxRun = Math.max(maxRun, daysBetween(runStart, runEnd));
        }
        return maxRun;
    }, [data.date_ranges]);

    // A long filing (more than long_notice.days in a row) needs the longer notice.
    const notice =
        kind === 'leave' && type
            ? Math.max(type.min_notice_days, type.long_notice && longestConsecutive > type.long_notice.days ? type.long_notice.notice : 0)
            : 0;
    const earliestDate =
        kind === 'leave'
            ? type && type.min_notice_days > 0
                ? addDays(today, type.min_notice_days)
                : undefined
            : kind === 'overtime'
              ? today
              : undefined;

    const updateRange = (index: number, patch: Partial<LeaveDateRange>) => {
        setData(
            'date_ranges',
            data.date_ranges.map((row, i) => (i === index ? { ...row, ...patch } : row)),
        );
    };

    const stepRangeEnd = (index: number, delta: number) => {
        const row = data.date_ranges[index];
        if (!row?.start_date) return;
        const base = row.end_date || row.start_date;
        const nextEnd = addDays(base, delta);
        updateRange(index, { end_date: nextEnd < row.start_date ? row.start_date : nextEnd });
    };

    const addDateRange = () => {
        const last = data.date_ranges[data.date_ranges.length - 1];
        const candidate = last?.end_date ? addDays(last.end_date, 1) : firstDay;
        const nextDay = earliestDate && candidate < earliestDate ? earliestDate : candidate;
        setData('date_ranges', [...data.date_ranges, { start_date: nextDay, end_date: nextDay, half_day: '' }]);
    };

    const removeDateRange = (index: number) => {
        if (data.date_ranges.length <= 1) return;
        setData(
            'date_ranges',
            data.date_ranges.filter((_, i) => i !== index),
        );
    };

    const confirm = useConfirm();
    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        const displayedDays = kind === 'leave' ? totalRequestedDays : totalCalendarDays;
        const rangeNote =
            usesDateRanges && displayedDays > 0
                ? ` (${fmtDays(displayedDays)}${data.date_ranges.length > 1 ? ` across ${data.date_ranges.length} date ranges` : ''})`
                : '';
        const singleAbsenceDate =
            kind === 'absence_notice' && data.date_ranges.length === 1 && data.date_ranges[0].start_date === data.date_ranges[0].end_date
                ? data.date_ranges[0].start_date
                : null;
        const ok = await confirm(
            kind === 'absence_notice'
                ? {
                      title: singleAbsenceDate ? 'Report this absence?' : 'Report these absences?',
                      description: singleAbsenceDate
                          ? `The absence on ${fmtDate(singleAbsenceDate)} is recorded now, with the time you report it. The day is unpaid unless leave is filed and approved for it.`
                          : `${fmtDays(totalCalendarDays)}${data.date_ranges.length > 1 ? ` across ${data.date_ranges.length} date ranges` : ''} will be recorded now (rest days skipped). Those days are unpaid unless leave is filed and approved.`,
                      confirmLabel: 'Report absence',
                  }
                : {
                      title: `File this ${KINDS[kind].label.toLowerCase()} request?`,
                      description: `${forSelf || !person ? 'Your request' : `The request for ${fullName(person)}`} is sent for approval${rangeNote}. You can cancel it while it is pending.`,
                      confirmLabel: 'File request',
                  },
        );
        if (!ok) return;
        const keep = new Set(['kind', 'reason', ...(canPick ? ['employee_id'] : []), ...FIELDS[kind]]);
        form.transform((d) => {
            const out: Record<string, unknown> = Object.fromEntries(
                Object.entries(d).filter(([k, v]) => keep.has(k) && v !== '' && v !== null),
            );
            if (kind === 'schedule_change' && d.requested_rest_day) {
                delete out.requested_time_in;
                delete out.requested_time_out;
            }
            if (usesDateRanges) {
                out.date_ranges = d.date_ranges.map((r) => ({
                    start_date: r.start_date,
                    end_date: r.end_date,
                    ...(kind === 'leave' && allowHalfDay && r.half_day ? { half_day: r.half_day } : {}),
                }));
            }
            return out;
        });
        form.post(REQUESTS_URL, { preserveScroll: true, onSuccess: onDone });
    };

    // Field errors that have no input on this form (e.g. balance or policy checks) go on top.
    const shown = new Set(['employee_id', 'reason', ...FIELDS[kind]]);
    const orphanErrors = Object.entries(err).filter(([k, v]) => v && !shown.has(k) && !k.startsWith('date_ranges.'));

    const employeeField = canPick ? (
        <Field label="Employee" error={err.employee_id}>
            <Select value={data.employee_id} onValueChange={(v) => setData((d) => ({ ...d, employee_id: v, leave_type_id: '' }))}>
                <SelectTrigger>
                    <SelectValue placeholder="Select employee" />
                </SelectTrigger>
                <SelectContent>
                    {employees.map((e) => (
                        <SelectItem key={e.id} value={String(e.id)}>
                            {fullName(e)}
                            {self?.id === e.id ? ' (me)' : ''}
                            {e.entity?.name ? <span className="text-muted-foreground"> · {e.entity.name}</span> : null}
                            {e.position ? <span className="text-muted-foreground"> · {e.position}</span> : null}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </Field>
    ) : null;

    const workDateField = (
        <Field
            label={kind === 'schedule_change' ? 'Day to change' : kind === 'absence_notice' ? 'Day you will be absent' : 'Date'}
            error={err.work_date}
            hint={
                kind === 'correction'
                    ? 'Today or an earlier day.'
                    : kind === 'official_business' || kind === 'absence_notice'
                      ? undefined
                      : 'Today or a later day — file before it happens.'
            }
        >
            <DatePicker
                value={data.work_date}
                max={kind === 'correction' ? today : undefined}
                min={kind === 'overtime' || kind === 'undertime' || kind === 'schedule_change' ? today : undefined}
                clearable={false}
                onChange={(v) => setData('work_date', v)}
                className={cn(err.work_date && 'border-destructive')}
            />
        </Field>
    );

    const footerSummary = usesDateRanges
        ? totalRequestedDays > 0
            ? `${fmtDays(kind === 'leave' ? totalRequestedDays : totalCalendarDays)}${data.date_ranges.length > 1 ? ` across ${data.date_ranges.length} ranges` : ''}`
            : 'Select dates to calculate days'
        : data.work_date
          ? `For ${fmtDate(data.work_date, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })}`
          : null;

    const renderDateRanges = ({
        singleRowTitle,
        showDuration,
        wholeDayOnlyNote,
        footerHint,
        rightHint,
    }: {
        singleRowTitle: string;
        showDuration: boolean;
        wholeDayOnlyNote?: string;
        footerHint: string;
        rightHint?: string;
    }) => {
        const badgeDays = showDuration ? totalRequestedDays : totalCalendarDays;

        return (
            <section className="bg-muted/20 space-y-3 rounded-xl border p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <CalendarRange className="text-muted-foreground size-4" />
                        <span className="text-xs font-semibold tracking-wide uppercase">Date ranges</span>
                        {badgeDays > 0 && (
                            <span className="bg-background text-foreground rounded-full border px-2 py-0.5 text-[11px] font-medium tabular-nums">
                                {fmtDays(badgeDays)}
                                {data.date_ranges.length > 1 ? ` · ${data.date_ranges.length} ranges` : ''}
                            </span>
                        )}
                    </div>
                    <Button type="button" variant="outline" size="sm" className="bg-background h-7 gap-1 px-2.5 text-xs" onClick={addDateRange}>
                        <Plus className="size-3.5" />
                        Add date range
                    </Button>
                </div>

                {err.date_ranges && <InputError message={err.date_ranges} />}

                <div className="space-y-2.5">
                    {data.date_ranges.map((row, idx) => {
                        const calDays = rowSpan(row);
                        const effDays = showDuration ? rowDays(row) : calDays;
                        const startErr = err[`date_ranges.${idx}.start_date`];
                        const endErr = err[`date_ranges.${idx}.end_date`];
                        const halfErr = err[`date_ranges.${idx}.half_day`];

                        return (
                            <div key={idx} className="bg-card space-y-3 rounded-lg border p-3.5 shadow-2xs">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-muted-foreground text-xs font-medium">
                                        {data.date_ranges.length > 1 ? `Range ${idx + 1}` : singleRowTitle}
                                        {effDays > 0 && (
                                            <span className="text-foreground ml-1.5 font-semibold tabular-nums">
                                                · {fmtDays(effDays)}
                                                {showDuration && row.half_day
                                                    ? ` (${row.half_day === 'am' ? (calDays > 1 ? 'mornings' : 'morning') : calDays > 1 ? 'afternoons' : 'afternoon'})`
                                                    : ''}
                                            </span>
                                        )}
                                    </span>
                                    <div className="flex items-center gap-1.5">
                                        <div className="bg-muted/30 inline-flex items-center rounded-md border">
                                            <button
                                                type="button"
                                                onClick={() => stepRangeEnd(idx, -1)}
                                                disabled={calDays <= 1}
                                                className="text-muted-foreground hover:text-foreground inline-flex size-6 items-center justify-center rounded-l transition-colors disabled:opacity-40"
                                                title="Shorten range by 1 day"
                                                aria-label={`Shorten date range ${idx + 1} by 1 day`}
                                            >
                                                <Minus className="size-3" />
                                            </button>
                                            <span className="border-x px-2 text-[11px] font-medium tabular-nums">
                                                {calDays > 0 ? `${calDays}d` : '—'}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => stepRangeEnd(idx, 1)}
                                                className="text-muted-foreground hover:text-foreground inline-flex size-6 items-center justify-center rounded-r transition-colors"
                                                title="Extend range by 1 day"
                                                aria-label={`Extend date range ${idx + 1} by 1 day`}
                                            >
                                                <Plus className="size-3" />
                                            </button>
                                        </div>
                                        {data.date_ranges.length > 1 && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                className="text-muted-foreground hover:text-destructive size-6"
                                                onClick={() => removeDateRange(idx)}
                                                title="Remove date range"
                                                aria-label={`Remove date range ${idx + 1}`}
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        )}
                                    </div>
                                </div>

                                <div className={cn('grid gap-3', showDuration ? 'md:grid-cols-[1fr_1fr_minmax(240px,1.25fr)]' : 'sm:grid-cols-2')}>
                                    <Field label="First day" error={startErr}>
                                        <DatePicker
                                            value={row.start_date}
                                            min={earliestDate}
                                            clearable={false}
                                            placeholder="First day"
                                            className={cn(startErr && 'border-destructive')}
                                            onChange={(v) =>
                                                updateRange(idx, {
                                                    start_date: v,
                                                    end_date: row.end_date < v ? v : row.end_date,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field label="Last day" error={endErr}>
                                        <DatePicker
                                            value={row.end_date}
                                            min={row.start_date}
                                            clearable={false}
                                            placeholder="Last day"
                                            className={cn(endErr && 'border-destructive')}
                                            onChange={(v) => updateRange(idx, { end_date: v })}
                                        />
                                    </Field>
                                    {showDuration && (
                                        <Field label="Duration" error={halfErr}>
                                            <div className="bg-muted grid h-9 grid-cols-3 gap-1 rounded-md border p-0.5">
                                                {(
                                                    [
                                                        ['', 'Whole day'],
                                                        ['am', 'Morning'],
                                                        ['pm', 'Afternoon'],
                                                    ] as const
                                                ).map(([v, label]) => (
                                                    <button
                                                        key={v || 'whole'}
                                                        type="button"
                                                        onClick={() => updateRange(idx, { half_day: v })}
                                                        className={cn(
                                                            'rounded px-2 text-xs font-medium transition-colors',
                                                            row.half_day === v
                                                                ? 'bg-background text-foreground shadow-xs'
                                                                : 'text-muted-foreground hover:text-foreground',
                                                        )}
                                                    >
                                                        {label}
                                                    </button>
                                                ))}
                                            </div>
                                        </Field>
                                    )}
                                </div>
                                {wholeDayOnlyNote && <p className="text-muted-foreground text-[11px]">{wholeDayOnlyNote}</p>}
                            </div>
                        );
                    })}
                </div>

                <div className="text-muted-foreground flex flex-wrap items-center justify-between gap-2 text-[11px]">
                    <span>{footerHint}</span>
                    {rightHint && <span className="font-medium">{rightHint}</span>}
                </div>
            </section>
        );
    };

    return (
        <form className="flex min-h-0 flex-1 flex-col" onSubmit={submit}>
            {/* Sticky Header */}
            <DialogHeader className="shrink-0 border-b px-6 py-4 pr-12">
                <div className="flex items-start gap-3">
                    {onBack && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="-ml-2 mt-0.5 size-8 shrink-0"
                            onClick={onBack}
                            aria-label="Back to request types"
                        >
                            <ArrowLeft className="size-4" />
                        </Button>
                    )}
                    <span className={cn('mt-0.5 inline-flex size-9 shrink-0 items-center justify-center rounded-lg border', TONE[meta.tone])}>
                        <meta.icon className="size-4" />
                    </span>
                    <div className="min-w-0 flex-1 text-left">
                        <DialogTitle>{kind === 'absence_notice' ? meta.label : `File ${meta.label.toLowerCase()}`}</DialogTitle>
                        <DialogDescription className="mt-0.5">{meta.description}</DialogDescription>
                    </div>
                </div>
            </DialogHeader>

            {/* Scrollable Body */}
            <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                {orphanErrors.length > 0 && (
                    <div className={cn('rounded-lg border px-3.5 py-2.5 text-sm', TONE.rose)}>
                        {orphanErrors.map(([k, v]) => (
                            <p key={k}>{v}</p>
                        ))}
                    </div>
                )}

                {/* =====================================================================
                 * LEAVE REQUEST
                 * ===================================================================== */}
                {kind === 'leave' && (
                    <>
                        {person && types.length === 0 && (
                            <div className={cn('rounded-lg border px-3.5 py-2.5 text-sm', TONE.amber)}>
                                No leave types are enabled for {forSelf ? 'you' : fullName(person)}. HR can enable them on the employee record in the
                                Employee Directory.
                            </div>
                        )}

                        <div className={cn('grid gap-4', canPick && 'sm:grid-cols-2')}>
                            {employeeField}
                            <Field label="Leave type" error={err.leave_type_id}>
                                <Select
                                    value={data.leave_type_id}
                                    onValueChange={(v) => {
                                        // Leave that must be filed ahead can't start before its earliest date.
                                        const picked = types.find((t) => String(t.id) === v);
                                        const noticeDays = picked?.min_notice_days ?? 0;
                                        const first = noticeDays > 0 ? addDays(today, noticeDays) : null;
                                        const allowsHalf = picked?.allow_half_day !== false;
                                        setData((d) => ({
                                            ...d,
                                            leave_type_id: v,
                                            date_ranges: d.date_ranges.map((row) => {
                                                const start = first && row.start_date < first ? first : row.start_date;
                                                const end = row.end_date < start ? start : row.end_date;
                                                return {
                                                    start_date: start,
                                                    end_date: end,
                                                    half_day: allowsHalf ? row.half_day : '',
                                                };
                                            }),
                                        }));
                                    }}
                                    disabled={types.length === 0}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder="Select leave type" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {types.map((t) => {
                                            const b = forSelf ? balances.find((x) => x.leave_type_id === t.id) : undefined;
                                            return (
                                                <SelectItem key={t.id} value={String(t.id)}>
                                                    {t.name}
                                                    <span className="text-muted-foreground">
                                                        {b?.available != null
                                                            ? ` · ${fmtDays(b.available)} left`
                                                            : t.max_days_per_filing
                                                              ? ` · up to ${fmtDays(t.max_days_per_filing)}`
                                                              : ''}
                                                        {!t.is_paid ? ' · unpaid' : ''}
                                                    </span>
                                                </SelectItem>
                                            );
                                        })}
                                    </SelectContent>
                                </Select>
                            </Field>
                        </div>

                        {type && <LeavePolicy type={type} balance={balance} />}

                        {/* Dynamic Date Ranges Section */}
                        {renderDateRanges({
                            singleRowTitle: 'Leave schedule',
                            showDuration: allowHalfDay,
                            wholeDayOnlyNote: !allowHalfDay && type ? `Whole day only for ${type.name}.` : undefined,
                            footerHint:
                                totalCalendarDays > 1
                                    ? `${totalCalendarDays} calendar days selected. ${type?.counts_calendar_days ? 'This leave counts calendar days.' : 'Rest days and holidays in between are not deducted.'}`
                                    : 'Use + / − to adjust days, or add another range for separate dates or half-days.',
                            rightHint: notice > 0 ? `Earliest start: ${fmtDate(addDays(today, notice))}` : undefined,
                        })}

                        {/* Reason + Supporting Document side-by-side */}
                        <div className="grid gap-4 sm:grid-cols-5">
                            <Field label="Reason" error={err.reason} className="sm:col-span-3">
                                <Textarea
                                    value={data.reason}
                                    onChange={(e) => setData('reason', e.target.value)}
                                    rows={4}
                                    maxLength={500}
                                    placeholder={PLACEHOLDER.leave}
                                />
                            </Field>
                            <AttachmentField
                                className="sm:col-span-2"
                                label={type && type.attachment_required_after_days !== null ? 'Supporting document' : 'Supporting document (optional)'}
                                hint="e.g. medical certificate, birth or death certificate."
                                file={data.attachment}
                                error={err.attachment}
                                onChange={(file) => setData('attachment', file)}
                            />
                        </div>
                    </>
                )}

                {/* =====================================================================
                 * REPORT AN ABSENCE
                 * ===================================================================== */}
                {kind === 'absence_notice' && (
                    <>
                        <div className={cn('flex gap-2.5 rounded-lg border px-3.5 py-2.5 text-xs', TONE.rose)}>
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            <p>
                                Report at least <strong>3 hours before your shift starts</strong>. A later notice, or none, is an unauthorized absence;
                                two scheduled days in a row without notice are treated as AWOL. To be paid for the day, also file leave for it.
                            </p>
                        </div>

                        {employeeField && <div className="sm:max-w-md">{employeeField}</div>}

                        {renderDateRanges({
                            singleRowTitle: 'Absence dates',
                            showDuration: false,
                            footerHint: 'Rest days within a range are skipped automatically; 3-hour notice is checked against each day’s shift.',
                        })}

                        <Field label="Reason" error={err.reason}>
                            <Textarea
                                value={data.reason}
                                onChange={(e) => setData('reason', e.target.value)}
                                rows={3}
                                maxLength={500}
                                placeholder={PLACEHOLDER.absence_notice}
                            />
                        </Field>
                    </>
                )}

                {/* =====================================================================
                 * OVERTIME
                 * ===================================================================== */}
                {kind === 'overtime' && (
                    <>
                        <div className={cn('flex gap-2.5 rounded-lg border px-3.5 py-2.5 text-xs', TONE.blue)}>
                            <Info className="mt-0.5 size-4 shrink-0" />
                            <p>
                                No need to estimate hours. Once approved, you are paid for the overtime the time clock records that day, once that
                                day’s accomplishment report is written. {describeOvertime(overtimePolicy)}
                            </p>
                        </div>

                        {employeeField && <div className="sm:max-w-md">{employeeField}</div>}

                        {renderDateRanges({
                            singleRowTitle: 'Overtime dates',
                            showDuration: false,
                            footerHint: 'Today or later — file before overtime is rendered. Rest days are allowed for rest-day overtime.',
                        })}

                        <Field label="Reason" error={err.reason}>
                            <Textarea
                                value={data.reason}
                                onChange={(e) => setData('reason', e.target.value)}
                                rows={3}
                                maxLength={500}
                                placeholder={PLACEHOLDER.overtime}
                            />
                        </Field>
                    </>
                )}

                {/* =====================================================================
                 * TIME CORRECTION
                 * ===================================================================== */}
                {kind === 'correction' && (
                    <>
                        <div className={cn('grid gap-4', canPick ? 'sm:grid-cols-2' : 'sm:max-w-xs')}>
                            {employeeField}
                            {workDateField}
                        </div>

                        <section className="bg-muted/20 space-y-3 rounded-xl border p-4">
                            <div className="flex items-center gap-2">
                                <Clock className="text-muted-foreground size-4" />
                                <div>
                                    <p className="text-xs font-semibold tracking-wide uppercase">Corrected punches</p>
                                    <p className="text-muted-foreground text-[11px]">
                                        Fill only the times that are wrong or missing — the others stay as recorded.
                                    </p>
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                {(
                                    [
                                        ['requested_time_in', 'Check-in'],
                                        ['requested_break_out', 'Break out'],
                                        ['requested_break_in', 'Break in'],
                                        ['requested_time_out', 'Check-out'],
                                    ] as const
                                ).map(([key, label]) => (
                                    <Field key={key} label={label} error={err[key]}>
                                        <TimePicker
                                            value={data[key]}
                                            onChange={(v) => setData(key, v)}
                                            placeholder="—"
                                            className={cn('bg-background', err[key] && 'border-destructive')}
                                        />
                                    </Field>
                                ))}
                            </div>
                        </section>

                        <Field label="Reason" error={err.reason}>
                            <Textarea
                                value={data.reason}
                                onChange={(e) => setData('reason', e.target.value)}
                                rows={3}
                                maxLength={500}
                                placeholder={PLACEHOLDER.correction}
                            />
                        </Field>
                    </>
                )}

                {/* =====================================================================
                 * OFFICIAL BUSINESS
                 * ===================================================================== */}
                {kind === 'official_business' && (
                    <>
                        <div className={cn('flex gap-2.5 rounded-lg border px-3.5 py-2.5 text-xs', TONE.emerald)}>
                            <Info className="mt-0.5 size-4 shrink-0" />
                            <p>Covers the whole day. Once approved, your full shift counts as worked and you don’t need to check in or out.</p>
                        </div>

                        <div className={cn('grid gap-4', canPick && 'sm:grid-cols-2')}>
                            {employeeField}
                            <Field label="Where (destination)" error={err.destination}>
                                <Input
                                    value={data.destination}
                                    maxLength={255}
                                    onChange={(e) => setData('destination', e.target.value)}
                                    placeholder="e.g. BIR RDO 47, East Makati"
                                />
                            </Field>
                        </div>

                        {renderDateRanges({
                            singleRowTitle: 'Official business dates',
                            showDuration: false,
                            footerHint: 'Rest days within a selected range are skipped automatically.',
                        })}

                        <div className="grid gap-4 sm:grid-cols-5">
                            <Field label="Reason" error={err.reason} className="sm:col-span-3">
                                <Textarea
                                    value={data.reason}
                                    onChange={(e) => setData('reason', e.target.value)}
                                    rows={4}
                                    maxLength={500}
                                    placeholder={PLACEHOLDER.official_business}
                                />
                            </Field>
                            <AttachmentField
                                className="sm:col-span-2"
                                label="Supporting document (optional)"
                                hint="e.g. travel order, invitation, memo or receipt."
                                file={data.attachment}
                                error={err.attachment}
                                onChange={(file) => setData('attachment', file)}
                            />
                        </div>
                    </>
                )}

                {/* =====================================================================
                 * LEGACY: UNDERTIME & SCHEDULE CHANGE
                 * ===================================================================== */}
                {kind === 'undertime' && (
                    <>
                        <div className={cn('grid gap-4', canPick ? 'sm:grid-cols-3' : 'sm:grid-cols-2')}>
                            {employeeField}
                            {workDateField}
                            <Field label="Leaving at" error={err.requested_time_out} hint="Must be before your shift ends. Undertime is not paid.">
                                <TimePicker
                                    value={data.requested_time_out}
                                    onChange={(v) => setData('requested_time_out', v)}
                                    className={cn(err.requested_time_out && 'border-destructive')}
                                />
                            </Field>
                        </div>

                        <Field label="Reason" error={err.reason}>
                            <Textarea
                                value={data.reason}
                                onChange={(e) => setData('reason', e.target.value)}
                                rows={3}
                                maxLength={500}
                                placeholder={PLACEHOLDER.undertime}
                            />
                        </Field>
                    </>
                )}

                {kind === 'schedule_change' && (
                    <>
                        <div className={cn('grid gap-4', canPick ? 'sm:grid-cols-2' : 'sm:max-w-xs')}>
                            {employeeField}
                            {workDateField}
                        </div>

                        <section className="bg-muted/20 space-y-3 rounded-xl border p-4">
                            <div className="bg-muted grid grid-cols-2 gap-1 rounded-md border p-1">
                                {[
                                    [false, 'Work a different shift'],
                                    [true, 'Make it a rest day'],
                                ].map(([v, label]) => (
                                    <button
                                        key={String(v)}
                                        type="button"
                                        onClick={() => setData('requested_rest_day', v as boolean)}
                                        className={cn(
                                            'rounded px-2 py-1.5 text-sm font-medium transition-colors',
                                            data.requested_rest_day === v
                                                ? 'bg-background text-foreground shadow-sm'
                                                : 'text-muted-foreground hover:text-foreground',
                                        )}
                                    >
                                        {label as string}
                                    </button>
                                ))}
                            </div>
                            {!data.requested_rest_day && (
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Field label="New shift starts" error={err.requested_time_in}>
                                        <TimePicker
                                            value={data.requested_time_in}
                                            onChange={(v) => setData('requested_time_in', v)}
                                            className={cn('bg-background', err.requested_time_in && 'border-destructive')}
                                        />
                                    </Field>
                                    <Field label="New shift ends" error={err.requested_time_out}>
                                        <TimePicker
                                            value={data.requested_time_out}
                                            onChange={(v) => setData('requested_time_out', v)}
                                            className={cn('bg-background', err.requested_time_out && 'border-destructive')}
                                        />
                                    </Field>
                                </div>
                            )}
                            <p className="text-muted-foreground text-[11px]">
                                Once approved, the roster for this day is updated and lateness is measured against the new shift.
                            </p>
                        </section>

                        <Field label="Reason" error={err.reason}>
                            <Textarea
                                value={data.reason}
                                onChange={(e) => setData('reason', e.target.value)}
                                rows={3}
                                maxLength={500}
                                placeholder={PLACEHOLDER.schedule_change}
                            />
                        </Field>
                    </>
                )}
            </div>

            {/* Sticky Footer */}
            <DialogFooter className="bg-muted/20 shrink-0 flex-row items-center justify-between gap-3 border-t px-6 py-3.5 sm:justify-between">
                <p className="text-muted-foreground hidden text-xs sm:block">{footerSummary}</p>
                <div className="ml-auto flex items-center gap-2">
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button type="submit" disabled={processing || (kind === 'leave' && !data.leave_type_id) || (canPick && !data.employee_id)}>
                        {processing && <Loader2 className="size-4 animate-spin" />}
                        {kind === 'absence_notice' ? 'Report absence' : 'Submit for approval'}
                    </Button>
                </div>
            </DialogFooter>
        </form>
    );
}

function LeavePolicy({ type, balance }: { type: LeaveTypeOption; balance?: Balance }) {
    const notes = [
        type.legal_basis,
        !type.is_paid && 'Unpaid',
        type.min_notice_days > 0 && `File at least ${type.min_notice_days} days ahead`,
        type.long_notice && `${type.long_notice.notice} days ahead for more than ${type.long_notice.days} days in a row`,
        type.attachment_required_after_days === 0
            ? 'Supporting document required'
            : type.attachment_required_after_days
              ? `Document required beyond ${fmtDays(type.attachment_required_after_days)}`
              : null,
        type.max_days_per_filing && `Up to ${fmtDays(type.max_days_per_filing)} per filing`,
        type.min_service_months > 0 && `After ${type.min_service_months} months of service`,
    ].filter(Boolean);

    return (
        <div className="bg-muted/40 flex items-start gap-2.5 rounded-lg border px-3.5 py-2.5 text-xs">
            <Info className="text-muted-foreground mt-0.5 size-4 shrink-0" />
            <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                {balance?.available != null && (
                    <span className="font-medium">
                        {fmtDays(balance.available)} available
                        {balance.reserved > 0 && (
                            <span className="text-muted-foreground font-normal"> ({fmtDays(balance.reserved)} on hold)</span>
                        )}
                    </span>
                )}
                <span className="text-muted-foreground">{notes.join(' · ')}</span>
            </div>
        </div>
    );
}
