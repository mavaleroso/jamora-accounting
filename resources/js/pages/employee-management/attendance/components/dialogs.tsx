import { useForm } from '@inertiajs/react';
import { CalendarCheck, Crosshair, Loader2, MapPin } from 'lucide-react';
import * as React from 'react';
import InputError from '@/components/input-error';
import { RichTextEditor } from '@/components/rich-text-editor';
import { useConfirm } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { TimePicker } from '@/components/ui/time-picker';
import { cn } from '@/lib/utils';
import {
    ATTENDANCE_URL,
    companyDot,
    fmtDate,
    fmtHours,
    fmtTime,
    fullName,
    htmlToText,
    toTimeInput,
    type AttendanceRequestRow,
    type BranchLocation,
    type Company,
    type DtrRow,
    type Person,
} from '../lib';
import { useGeofence } from '../use-geofence';

function Field({ label, error, hint, children, className }: { label: string; error?: string; hint?: React.ReactNode; children: React.ReactNode; className?: string }) {
    return (
        <div className={cn('space-y-1.5', className)}>
            <Label className="text-xs font-medium">{label}</Label>
            {children}
            {error ? <InputError message={error} /> : hint ? <p className="text-[11px] text-muted-foreground">{hint}</p> : null}
        </div>
    );
}

type Open = { open: boolean; onOpenChange: (open: boolean) => void };

/** Renders the body only while open, so each opening starts from fresh defaults. */
function Shell({ open, onOpenChange, className, children }: Open & { className?: string; children: React.ReactNode }) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className={cn('sm:max-w-lg', className)}>{open && children}</DialogContent>
        </Dialog>
    );
}

/* ----------------------------------------------------------------------------------------------
 * Checkout remark (employee)
 * -------------------------------------------------------------------------------------------- */

/** Checking out always asks what was accomplished; a remark is required when a punch is missing. */
export function CheckoutDialog({
    open,
    onOpenChange,
    onConfirm,
    processing,
    missing,
}: Open & { onConfirm: (data: { accomplishment: string; remark: string }) => void; processing: boolean; missing: string[] }) {
    const [accomplishment, setAccomplishment] = React.useState('');
    const [remark, setRemark] = React.useState('');
    const needsRemark = missing.length > 0;

    return (
        <Shell open={open} onOpenChange={onOpenChange} className="sm:max-w-3xl">
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    onConfirm({ accomplishment, remark: remark.trim() });
                }}
                className="space-y-4"
            >
                <DialogHeader>
                    <DialogTitle>Check out</DialogTitle>
                    <DialogDescription>Before you go, note what you got done today.</DialogDescription>
                </DialogHeader>
                <Field label="Today’s accomplishment">
                    <RichTextEditor
                        value={accomplishment}
                        onChange={setAccomplishment}
                        contentClassName="min-h-56 max-h-[50vh] overflow-y-auto"
                        placeholder="e.g. Fitted 6 walk-in patients, encoded lens orders, reconciled the cash drawer"
                        autoFocus
                    />
                </Field>
                {needsRemark && (
                    <Field label="Remarks" hint={missing.includes('break-out') || missing.includes('break-in') ? 'The standard unpaid break is still deducted.' : undefined}>
                        <div className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                            Your {missing.join(', ')} {missing.length === 1 ? 'is' : 'are'} missing. Tell HR why.
                        </div>
                        <Textarea
                            value={remark}
                            onChange={(e) => setRemark(e.target.value)}
                            maxLength={500}
                            rows={2}
                            placeholder="e.g. Worked through lunch with a walk-in patient"
                        />
                    </Field>
                )}
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                        Cancel
                    </Button>
                    <Button type="submit" disabled={!htmlToText(accomplishment) || (needsRemark && !remark.trim()) || processing}>
                        {processing && <Loader2 className="size-4 animate-spin" />}
                        Check out
                    </Button>
                </DialogFooter>
            </form>
        </Shell>
    );
}

/* ----------------------------------------------------------------------------------------------
 * Manual entry / edit (timekeeper)
 * -------------------------------------------------------------------------------------------- */

export type ManualEntryTarget = { employeeId?: number; date?: string; entry?: Partial<DtrRow> | null } | null;

export function ManualEntryDialog({
    open,
    onOpenChange,
    target,
    employees,
    today,
}: Open & { target: ManualEntryTarget; employees: Person[]; today: string }) {
    return (
        <Shell open={open} onOpenChange={onOpenChange} className="flex max-h-[92vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl">
            <ManualEntryForm target={target} employees={employees} today={today} onDone={() => onOpenChange(false)} />
        </Shell>
    );
}

function ManualEntryForm({ target, employees, today, onDone }: { target: ManualEntryTarget; employees: Person[]; today: string; onDone: () => void }) {
    const entry = target?.entry ?? null;
    const isEdit = Boolean(entry);
    const form = useForm({
        employee_id: String(target?.employeeId ?? entry?.employee_id ?? ''),
        work_date: target?.date ?? entry?.work_date ?? today,
        time_in: toTimeInput(entry?.time_in),
        break_out: toTimeInput(entry?.break_out),
        break_in: toTimeInput(entry?.break_in),
        time_out: toTimeInput(entry?.time_out),
        notes: '',
    });
    const { data, setData, errors, processing } = form;
    const employee = employees.find((e) => String(e.id) === data.employee_id) ?? entry?.employee;
    const confirm = useConfirm();

    return (
        <form
            className="flex min-h-0 flex-1 flex-col"
            onSubmit={async (e) => {
                e.preventDefault();
                if (!isEdit) {
                    const ok = await confirm({
                        title: 'Add this time record?',
                        description: `A manual time record for ${employee ? fullName(employee) : 'the employee'} on ${fmtDate(data.work_date, { weekday: 'short', month: 'short', day: 'numeric' })} is added. Manual entries are kept in the audit trail.`,
                        confirmLabel: 'Add record',
                    });
                    if (!ok) return;
                }
                form.post(`${ATTENDANCE_URL}/punch`, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <DialogHeader className="shrink-0 border-b px-6 py-4 pr-12">
                <DialogTitle>{isEdit ? 'Edit time record' : 'Add time record'}</DialogTitle>
                <DialogDescription>
                    {isEdit
                        ? `${fullName(employee)} · ${fmtDate(data.work_date, { weekday: 'short', month: 'short', day: 'numeric' })}`
                        : 'Record punches on behalf of an employee (e.g. a forgotten punch).'}
                </DialogDescription>
            </DialogHeader>

            <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                {!isEdit && (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Employee" error={errors.employee_id}>
                            <Select value={data.employee_id} onValueChange={(v) => setData('employee_id', v)}>
                                <SelectTrigger>
                                    <SelectValue placeholder="Select employee" />
                                </SelectTrigger>
                                <SelectContent>
                                    {employees.map((e) => (
                                        <SelectItem key={e.id} value={String(e.id)}>
                                            {fullName(e)}{' '}
                                            <span className="text-muted-foreground">
                                                · {e.entity?.name ? `${e.entity.name} (${e.employee_code})` : e.employee_code}
                                            </span>
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field label="Work date" error={errors.work_date}>
                            <DatePicker
                                value={data.work_date}
                                max={today}
                                clearable={false}
                                className={cn(errors.work_date && 'border-destructive')}
                                onChange={(v) => setData('work_date', v)}
                            />
                        </Field>
                    </div>
                )}

                <section className="bg-muted/20 space-y-3 rounded-xl border p-4">
                    <div>
                        <p className="text-xs font-semibold tracking-wide uppercase">Punches</p>
                        <p className="text-muted-foreground text-[11px]">
                            {entry?.scheduled_in
                                ? `Scheduled ${fmtTime(entry.scheduled_in)} – ${fmtTime(entry.scheduled_out)}. Hours, lates and OT are recomputed on save.`
                                : 'Enter the employee’s punches for the day. Leave blank for any punch not recorded.'}
                        </p>
                    </div>
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        {(
                            [
                                ['time_in', 'Check-in'],
                                ['break_out', 'Break out'],
                                ['break_in', 'Break in'],
                                ['time_out', 'Check-out'],
                            ] as const
                        ).map(([key, label]) => (
                            <Field key={key} label={label} error={errors[key]}>
                                <TimePicker
                                    value={data[key]}
                                    onChange={(v) => setData(key, v)}
                                    placeholder="—"
                                    className={cn('bg-background', errors[key] && 'border-destructive')}
                                />
                            </Field>
                        ))}
                    </div>
                </section>

                <Field label="Reason" error={errors.notes} hint="Saved to the record’s audit notes.">
                    <Textarea
                        value={data.notes}
                        onChange={(e) => setData('notes', e.target.value)}
                        rows={3}
                        placeholder="e.g. Forgot to clock out — confirmed with branch manager"
                    />
                </Field>

                {entry?.status === 'approved' && (
                    <p className="rounded-lg border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                        This record is approved. Saving changes sends it back for review.
                    </p>
                )}
            </div>

            <DialogFooter className="bg-muted/20 shrink-0 border-t px-6 py-3.5">
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
                <Button type="submit" disabled={processing || !data.employee_id}>
                    {processing && <Loader2 className="size-4 animate-spin" />}
                    Save record
                </Button>
            </DialogFooter>
        </form>
    );
}

/* ----------------------------------------------------------------------------------------------
 * Time correction request (employee, or HR on behalf). Overtime is pre-filed in Employee Requests.
 * -------------------------------------------------------------------------------------------- */

export type RequestTarget = { employeeId?: number; date?: string; entry?: DtrRow | null; type?: 'correction' } | null;

export function RequestDialog({
    open,
    onOpenChange,
    target,
    employees,
    today,
    canPickEmployee,
}: Open & { target: RequestTarget; employees: Person[]; today: string; canPickEmployee: boolean }) {
    return (
        <Shell open={open} onOpenChange={onOpenChange} className="flex max-h-[92vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl">
            <RequestForm target={target} employees={employees} today={today} canPickEmployee={canPickEmployee} onDone={() => onOpenChange(false)} />
        </Shell>
    );
}

function RequestForm({
    target,
    employees,
    today,
    canPickEmployee,
    onDone,
}: {
    target: RequestTarget;
    employees: Person[];
    today: string;
    canPickEmployee: boolean;
    onDone: () => void;
}) {
    const entry = target?.entry ?? null;
    const form = useForm({
        employee_id: String(target?.employeeId ?? entry?.employee_id ?? employees[0]?.id ?? ''),
        request_type: 'correction' as const,
        work_date: entry?.work_date ?? target?.date ?? today,
        requested_time_in: toTimeInput(entry?.time_in),
        requested_break_out: toTimeInput(entry?.break_out),
        requested_break_in: toTimeInput(entry?.break_in),
        requested_time_out: toTimeInput(entry?.time_out),
        reason: '',
    });
    const { data, setData, errors, processing } = form;
    const confirm = useConfirm();

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        const person = employees.find((p) => String(p.id) === data.employee_id);
        const ok = await confirm({
            title: 'File this time correction?',
            description: `A correction request for ${person ? fullName(person) : 'the employee'} on ${fmtDate(data.work_date, { weekday: 'short', month: 'short', day: 'numeric' })} is sent for review.`,
            confirmLabel: 'File request',
        });
        if (!ok) return;
        form.transform((d) => {
            // Only send the times that actually change, so approval doesn't overwrite good punches.
            const keys = ['time_in', 'break_out', 'break_in', 'time_out'] as const;
            const changed = Object.fromEntries(
                keys.map((k) => {
                    const v = d[`requested_${k}`];
                    return [`requested_${k}`, !v || v === toTimeInput(entry?.[k]) ? null : v];
                }),
            );
            return { ...d, ...changed };
        });
        form.post(`${ATTENDANCE_URL}/requests`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form className="flex min-h-0 flex-1 flex-col" onSubmit={submit}>
            <DialogHeader className="shrink-0 border-b px-6 py-4 pr-12">
                <DialogTitle>Request a time correction</DialogTitle>
                <DialogDescription>
                    Fix a missed or wrong punch. Only the times you change are sent for approval. Overtime is filed in advance under Employee Requests.
                </DialogDescription>
            </DialogHeader>

            <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                <div className={cn('grid gap-4', canPickEmployee && !entry ? 'sm:grid-cols-2' : 'sm:max-w-xs')}>
                    {canPickEmployee && !entry && (
                        <Field label="Employee" error={errors.employee_id}>
                            <Select value={data.employee_id} onValueChange={(v) => setData('employee_id', v)}>
                                <SelectTrigger>
                                    <SelectValue placeholder="Select employee" />
                                </SelectTrigger>
                                <SelectContent>
                                    {employees.map((e) => (
                                        <SelectItem key={e.id} value={String(e.id)}>
                                            {fullName(e)}
                                            {e.entity?.name && <span className="text-muted-foreground"> · {e.entity.name}</span>}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                    )}
                    <Field label="Work date" error={errors.work_date}>
                        <DatePicker
                            value={data.work_date}
                            max={today}
                            disabled={Boolean(entry)}
                            clearable={false}
                            className={cn(errors.work_date && 'border-destructive')}
                            onChange={(v) => setData('work_date', v)}
                        />
                    </Field>
                </div>

                {entry && (
                    <div className="bg-muted/40 rounded-lg border px-3.5 py-2.5 text-xs">
                        <span className="text-muted-foreground font-medium">On record: </span>
                        {fmtTime(entry.time_in)} → {fmtTime(entry.time_out)}
                        {entry.break_out && (
                            <span className="text-muted-foreground">
                                {' '}
                                · break {fmtTime(entry.break_out)}–{fmtTime(entry.break_in)}
                            </span>
                        )}
                        {Number(entry.ot_hours) > 0 && <span className="text-muted-foreground"> · OT {fmtHours(entry.ot_hours)} rendered</span>}
                    </div>
                )}

                <section className="bg-muted/20 space-y-3 rounded-xl border p-4">
                    <div>
                        <p className="text-xs font-semibold tracking-wide uppercase">Corrected punches</p>
                        <p className="text-muted-foreground text-[11px]">Fill only the times that are wrong or missing — the others stay as recorded.</p>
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
                            <Field key={key} label={label} error={errors[key]}>
                                <TimePicker
                                    value={data[key]}
                                    onChange={(v) => setData(key, v)}
                                    placeholder="—"
                                    className={cn('bg-background', errors[key] && 'border-destructive')}
                                />
                            </Field>
                        ))}
                    </div>
                </section>

                <Field label="Reason" error={errors.reason}>
                    <Textarea
                        value={data.reason}
                        onChange={(e) => setData('reason', e.target.value)}
                        rows={3}
                        maxLength={500}
                        placeholder="e.g. Forgot to check out, left at 6:05 PM"
                    />
                </Field>
            </div>

            <DialogFooter className="bg-muted/20 shrink-0 border-t px-6 py-3.5">
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
                <Button type="submit" disabled={processing}>
                    {processing && <Loader2 className="size-4 animate-spin" />}
                    Submit request
                </Button>
            </DialogFooter>
        </form>
    );
}

/* ----------------------------------------------------------------------------------------------
 * Reject a day (approver) — not credited in payroll
 * -------------------------------------------------------------------------------------------- */

export function RejectDayDialog({ open, onOpenChange, entry }: Open & { entry: DtrRow | null }) {
    return (
        <Shell open={open} onOpenChange={onOpenChange}>
            {entry && <RejectDayForm entry={entry} onDone={() => onOpenChange(false)} />}
        </Shell>
    );
}

function RejectDayForm({ entry, onDone }: { entry: DtrRow; onDone: () => void }) {
    const form = useForm({ remarks: '' });

    return (
        <form
            className="space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`${ATTENDANCE_URL}/${entry.id}/reject`, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <DialogHeader>
                <DialogTitle>Reject this day</DialogTitle>
                <DialogDescription>
                    {fullName(entry.employee)} · {fmtDate(entry.work_date, { weekday: 'short', month: 'short', day: 'numeric' })} · {fmtTime(entry.time_in)} –{' '}
                    {fmtTime(entry.time_out)}
                </DialogDescription>
            </DialogHeader>
            <p className="text-sm text-muted-foreground">
                The day will not be credited in payroll.
                {entry.pending_correction && ' The time correction the employee filed for this day is rejected too.'} You can undo this until payroll is approved.
            </p>
            <Field label="Reason" error={form.errors.remarks} hint="The employee sees this.">
                <Textarea
                    value={form.data.remarks}
                    onChange={(e) => form.setData('remarks', e.target.value)}
                    rows={3}
                    maxLength={255}
                    autoFocus
                    placeholder="e.g. No proof of attendance for this day"
                />
            </Field>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
                <Button type="submit" variant="destructive" disabled={form.processing || !form.data.remarks.trim()}>
                    {form.processing && <Loader2 className="size-4 animate-spin" />}
                    Reject day
                </Button>
            </DialogFooter>
        </form>
    );
}

/* ----------------------------------------------------------------------------------------------
 * Review a request (timekeeper)
 * -------------------------------------------------------------------------------------------- */

const REVIEW_COPY: Record<AttendanceRequestRow['request_type'], { label: string; effect: string }> = {
    correction: { label: 'Time correction', effect: 'The requested times replace the punches on record and hours are recomputed.' },
    overtime: { label: 'Overtime', effect: '' },
    official_business: { label: 'Official business', effect: 'The whole scheduled day counts as worked; the employee does not need to check in or out.' },
    undertime: { label: 'Undertime', effect: 'The early departure is authorised. The undertime is still deducted from pay.' },
    schedule_change: { label: 'Change of schedule', effect: 'The roster for this day is replaced and lateness is measured against the new schedule.' },
};

export function ReviewDialog({ open, onOpenChange, request, decision }: Open & { request: AttendanceRequestRow | null; decision: 'approved' | 'rejected' }) {
    return (
        <Shell open={open} onOpenChange={onOpenChange}>
            {request && <ReviewForm request={request} decision={decision} onDone={() => onOpenChange(false)} />}
        </Shell>
    );
}

function ReviewForm({ request, decision, onDone }: { request: AttendanceRequestRow; decision: 'approved' | 'rejected'; onDone: () => void }) {
    const form = useForm({ status: decision, review_remarks: '' });
    const reject = decision === 'rejected';

    return (
        <form
            className="space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`${ATTENDANCE_URL}/requests/${request.id}/review`, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <DialogHeader>
                <DialogTitle>{reject ? 'Reject request' : 'Approve request'}</DialogTitle>
                <DialogDescription>
                    {fullName(request.employee)} · {REVIEW_COPY[request.request_type].label} for{' '}
                    {fmtDate(request.work_date, { weekday: 'short', month: 'short', day: 'numeric' })}
                </DialogDescription>
            </DialogHeader>
            {!reject && (
                <p className="text-sm text-muted-foreground">
                    {request.request_type === 'overtime'
                        ? 'Approves overtime for this day. All overtime the time clock records past the shift is paid.'
                        : REVIEW_COPY[request.request_type].effect}
                </p>
            )}
            <Field label={reject ? 'Reason for rejecting' : 'Note to employee (optional)'} error={form.errors.review_remarks ?? form.errors.status}>
                <Textarea
                    value={form.data.review_remarks}
                    onChange={(e) => form.setData('review_remarks', e.target.value)}
                    rows={3}
                    maxLength={255}
                    autoFocus
                    placeholder={reject ? 'e.g. CCTV shows arrival at 8:40 AM' : ''}
                />
            </Field>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
                <Button type="submit" variant={reject ? 'destructive' : 'default'} disabled={form.processing || (reject && !form.data.review_remarks.trim())}>
                    {form.processing && <Loader2 className="size-4 animate-spin" />}
                    {reject ? 'Reject' : 'Approve'}
                </Button>
            </DialogFooter>
        </form>
    );
}

/* ----------------------------------------------------------------------------------------------
 * Daily close (timekeeper)
 * -------------------------------------------------------------------------------------------- */

export function DailyCloseDialog({ open, onOpenChange, today }: Open & { today: string }) {
    return (
        <Shell open={open} onOpenChange={onOpenChange}>
            <DailyCloseForm today={today} onDone={() => onOpenChange(false)} />
        </Shell>
    );
}

function DailyCloseForm({ today, onDone }: { today: string; onDone: () => void }) {
    const yesterday = React.useMemo(() => {
        const [y, m, d] = today.split('-').map(Number);
        const dt = new Date(y, m - 1, d - 1);
        return `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;
    }, [today]);
    const form = useForm({ date: yesterday });

    return (
        <form
            className="space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`${ATTENDANCE_URL}/daily-close`, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <DialogHeader>
                <DialogTitle className="flex items-center gap-2">
                    <CalendarCheck className="size-5" /> Close a work day
                </DialogTitle>
                <DialogDescription>Fills in the day for everyone who didn’t punch. Safe to run again — existing punches are never touched.</DialogDescription>
            </DialogHeader>
            <ul className="space-y-1 rounded-lg border bg-muted/40 p-3 text-xs text-muted-foreground">
                <li>• Scheduled, no punch, no leave → <span className="font-medium text-foreground">Absent</span></li>
                <li>• Approved leave → <span className="font-medium text-foreground">On leave</span></li>
                <li>• Regular holiday not worked → <span className="font-medium text-foreground">Holiday (paid)</span></li>
                <li>• Rest days & special non-working days → no record</li>
            </ul>
            <Field label="Day to close" error={form.errors.date}>
                <DatePicker
                    value={form.data.date}
                    max={yesterday}
                    clearable={false}
                    onChange={(v) => form.setData('date', v)}
                    className="w-48"
                />
            </Field>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing && <Loader2 className="size-4 animate-spin" />}
                    Close day
                </Button>
            </DialogFooter>
        </form>
    );
}

/* ----------------------------------------------------------------------------------------------
 * Geofence settings (timekeeper)
 * -------------------------------------------------------------------------------------------- */

export function GeofenceDialog({
    open,
    onOpenChange,
    branch,
    branches = [],
    companies = [],
}: Open & { branch: BranchLocation; branches?: BranchLocation[]; companies?: Company[] }) {
    return (
        <Shell open={open} onOpenChange={onOpenChange}>
            <GeofenceForm branch={branch} branches={branches} companies={companies} onDone={() => onOpenChange(false)} />
        </Shell>
    );
}

function GeofenceForm({
    branch,
    branches,
    companies,
    onDone,
}: {
    branch: BranchLocation;
    branches: BranchLocation[];
    companies: Company[];
    onDone: () => void;
}) {
    const list = branches.length > 0 ? branches : [branch];
    const [selectedId, setSelectedId] = React.useState<number | undefined>(() => branch.id ?? list[0]?.id);
    const active = list.find((b) => b.id === selectedId) ?? branch;

    const geo = useGeofence({ ...active, geofence_enforced: true });
    const form = useForm({
        entity_id: active.id ?? null,
        latitude: String(active.latitude),
        longitude: String(active.longitude),
        geofence_radius: String(active.geofence_radius),
        // The branch's own setting; the system-wide switch can override it.
        geofence_enforced: active.branch_geofence_enforced ?? active.geofence_enforced,
    });
    const { data, setData, errors } = form;

    const selectBranch = (id: number) => {
        setSelectedId(id);
        const next = list.find((b) => b.id === id);
        if (next) {
            setData({
                entity_id: next.id ?? null,
                latitude: String(next.latitude),
                longitude: String(next.longitude),
                geofence_radius: String(next.geofence_radius),
                geofence_enforced: next.branch_geofence_enforced ?? next.geofence_enforced,
            });
        }
    };

    return (
        <form
            className="space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({
                    ...d,
                    entity_id: d.entity_id ? Number(d.entity_id) : null,
                    latitude: Number(d.latitude),
                    longitude: Number(d.longitude),
                    geofence_radius: Number(d.geofence_radius),
                }));
                form.post(`${ATTENDANCE_URL}/geofence`, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <DialogHeader>
                <DialogTitle className="flex items-center gap-2">
                    <MapPin className="size-5" /> Company location & geofence
                </DialogTitle>
                <DialogDescription>{active.name} — employees of this company can only clock in within its allowed radius.</DialogDescription>
            </DialogHeader>

            {list.length > 1 && (
                <Field label="Company">
                    <Select value={String(active.id ?? '')} onValueChange={(v) => selectBranch(Number(v))}>
                        <SelectTrigger aria-label="Company">
                            <SelectValue placeholder="Select company" />
                        </SelectTrigger>
                        <SelectContent>
                            {list.map((b) => {
                                const enforced = b.branch_geofence_enforced ?? b.geofence_enforced;
                                return (
                                    <SelectItem key={b.id} value={String(b.id)}>
                                        <span className="inline-flex items-center gap-2">
                                            <span className={cn('size-2 shrink-0 rounded-full', companyDot(companies, b.id))} aria-hidden />
                                            <span>{b.name}</span>
                                            <span className="text-muted-foreground text-xs">
                                                · {enforced ? `${b.geofence_radius}m radius` : 'off'}
                                            </span>
                                        </span>
                                    </SelectItem>
                                );
                            })}
                        </SelectContent>
                    </Select>
                </Field>
            )}

            <div className="flex items-center justify-between gap-3 rounded-lg border bg-muted/40 p-3">
                <div className="min-w-0 text-xs">
                    <div className="font-medium">This device</div>
                    <div className="truncate font-mono text-muted-foreground">
                        {geo.coords
                            ? `${geo.coords.latitude.toFixed(5)}, ${geo.coords.longitude.toFixed(5)} (±${geo.coords.accuracy}m)`
                            : (geo.error ?? 'Locating…')}
                    </div>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    disabled={!geo.coords}
                    onClick={() =>
                        geo.coords && setData((d) => ({ ...d, latitude: geo.coords!.latitude.toFixed(6), longitude: geo.coords!.longitude.toFixed(6) }))
                    }
                >
                    <Crosshair className="size-4" /> Use this spot
                </Button>
            </div>

            <div className="grid grid-cols-2 gap-3">
                <Field label="Latitude" error={errors.latitude}>
                    <Input type="number" step="any" value={data.latitude} onChange={(e) => setData('latitude', e.target.value)} />
                </Field>
                <Field label="Longitude" error={errors.longitude}>
                    <Input type="number" step="any" value={data.longitude} onChange={(e) => setData('longitude', e.target.value)} />
                </Field>
            </div>
            <Field label="Allowed radius (meters)" error={errors.geofence_radius} hint="100–300m works for most branches; GPS indoors can drift ±50m.">
                <Input type="number" min="20" max="5000" value={data.geofence_radius} onChange={(e) => setData('geofence_radius', e.target.value)} className="w-32" />
            </Field>
            <div className="flex items-center justify-between gap-4 rounded-lg border p-3">
                <div>
                    <Label className="text-sm font-medium">Enforce geofence for {active.name}</Label>
                    <p className="text-xs text-muted-foreground">When off, punches still record location but are never blocked.</p>
                </div>
                <Switch checked={data.geofence_enforced} onCheckedChange={(v) => setData('geofence_enforced', v)} />
            </div>
            {active.geofence_system_enabled === false && (
                <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                    Geofencing is turned off for the whole system (ATTENDANCE_GEOFENCE_ENABLED=false), so no one is blocked from clocking in. This company setting
                    applies once it is turned back on.
                </p>
            )}
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onDone}>
                    Cancel
                </Button>
                <Button type="submit" disabled={form.processing}>
                    {form.processing && <Loader2 className="size-4 animate-spin" />}
                    Save
                </Button>
            </DialogFooter>
        </form>
    );
}
