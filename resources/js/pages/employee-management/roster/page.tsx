import { useConfirm } from '@/components/confirm-dialog';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { DatePicker } from '@/components/ui/date-picker';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { TimePicker } from '@/components/ui/time-picker';
import AppLayout from '@/layouts/app-layout';
import { hasPermission } from '@/lib/permissions';
import { toast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import type { Auth, BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Building2,
    Calendar,
    ChevronLeft,
    ChevronRight,
    Clock,
    Coffee,
    FileCheck2,
    Plus,
    Search,
    X,
} from 'lucide-react';
import * as React from 'react';
import { companyDot, type Company } from '../attendance/lib';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'People', href: '/employee-management' },
    { title: 'Shift & Roster', href: '/employee-management/roster' },
];

type DayInfo = {
    date: string;
    dayName: string;
    fullDate: string;
    isToday: boolean;
    holiday?: { name: string; type: string } | null;
};

type ShiftData = {
    id: number | null;
    /** The library shift the day was made with, if any. */
    shift_template_id?: number | null;
    break_minutes?: number;
    grace_minutes?: number;
    shift_name: string;
    shift_start: string | null;
    shift_end: string | null;
    is_rest_day: boolean;
    status: string;
    notes: string | null;
};

type EmployeeInfo = {
    id: number;
    entity_id?: number;
    entity?: Company | null;
    code: string;
    name: string;
    position: string | null;
};

type RosterRow = {
    employee: EmployeeInfo;
    shifts: Record<string, ShiftData>;
};

type DefaultShift = {
    id?: number | null;
    name: string;
    start: string;
    end: string;
    break_minutes?: number;
    grace_minutes?: number;
};

type LibraryShift = {
    id: number;
    entity_id?: number;
    code: string;
    name: string;
    start_time: string;
    end_time: string;
    break_minutes: number;
    grace_minutes: number;
    color: string | null;
    is_default: boolean;
};

type EmployeeOption = {
    id: number;
    entity_id?: number;
    entity?: Company | null;
    employee_code: string;
    firstname: string;
    lastname: string;
    position: string | null;
};

type Props = {
    days: DayInfo[];
    weekStart: string;
    weekEnd: string;
    employees: EmployeeOption[];
    companies?: Company[];
    rosterMatrix: RosterRow[];
    /** The shift everyone works unless rostered otherwise: the company default in Libraries › Shifts. */
    defaultShift: DefaultShift;
    defaultShiftsByCompany?: Record<number, DefaultShift>;
    /** The company's active shifts (Libraries › Shifts), the default first: offered as presets. */
    shiftTemplates?: LibraryShift[];
    shiftTemplatesByCompany?: Record<number, LibraryShift[]>;
    canManageShifts?: boolean;
    canManageRoster?: boolean;
};

const REST_PRESET = 'rest';
const ALL_COMPANIES = 'all';

/** "13:05:00" → "1:05 PM" */
const clock = (time: string) => {
    const [h, m] = time.split(':').map(Number);
    return `${((h + 11) % 12) + 1}:${String(m || 0).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
};

export default function ShiftRosterPage({
    days,
    weekStart,
    weekEnd,
    employees,
    companies = [],
    rosterMatrix,
    defaultShift,
    defaultShiftsByCompany = {},
    shiftTemplates = [],
    shiftTemplatesByCompany = {},
    canManageShifts = false,
    canManageRoster: canManageRosterProp,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const canManageRoster = canManageRosterProp ?? hasPermission(auth, 'roster.manage');

    const [companyFilter, setCompanyFilter] = React.useState<string>(ALL_COMPANIES);
    const [searchQuery, setSearchQuery] = React.useState<string>('');
    const [isShiftModalOpen, setIsShiftModalOpen] = React.useState(false);
    const [isSubmitting, setIsSubmitting] = React.useState(false);
    const confirm = useConfirm();

    const companyCounts = React.useMemo(() => {
        const counts: Record<number, number> = {};
        for (const row of rosterMatrix) {
            const cid = row.employee.entity_id ?? row.employee.entity?.id;
            if (cid) counts[cid] = (counts[cid] ?? 0) + 1;
        }
        return counts;
    }, [rosterMatrix]);

    const filteredMatrix = React.useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        return rosterMatrix.filter(({ employee }) => {
            const cid = employee.entity_id ?? employee.entity?.id;
            if (companyFilter !== ALL_COMPANIES && String(cid ?? '') !== companyFilter) {
                return false;
            }
            if (q) {
                const haystack = [employee.name, employee.code, employee.position, employee.entity?.name, employee.entity?.code];
                return haystack.some((v) => v?.toLowerCase().includes(q));
            }
            return true;
        });
    }, [rosterMatrix, companyFilter, searchQuery]);

    const filteredEmployees = React.useMemo(() => {
        if (companyFilter === ALL_COMPANIES) return employees;
        return employees.filter((e) => String(e.entity_id ?? e.entity?.id ?? '') === companyFilter);
    }, [employees, companyFilter]);

    const selectedCompany = companies.find((c) => String(c.id) === companyFilter) ?? null;
    const hasFilters = companyFilter !== ALL_COMPANIES || searchQuery.trim() !== '';

    // Form state
    const [formState, setFormState] = React.useState({
        employee_id: employees[0]?.id ? String(employees[0].id) : '',
        roster_date: days[0]?.date || new Date().toISOString().split('T')[0],
        // The library shift picked, if any; typing other hours makes it a custom shift for the day.
        shift_template_id: defaultShift.id ? String(defaultShift.id) : '',
        shift_name: defaultShift.name,
        shift_start: defaultShift.start.substring(0, 5),
        shift_end: defaultShift.end.substring(0, 5),
        break_minutes: defaultShift.break_minutes ?? 60,
        grace_minutes: defaultShift.grace_minutes ?? 5,
        is_rest_day: false,
        notes: '',
    });

    const selectedEmployee = employees.find((e) => String(e.id) === formState.employee_id) ?? null;
    const selectedEntityId = selectedEmployee?.entity_id ?? selectedEmployee?.entity?.id;
    const activeDefaultShift = (selectedEntityId ? defaultShiftsByCompany[selectedEntityId] : undefined) ?? defaultShift;
    const activeShiftTemplates = (selectedEntityId ? shiftTemplatesByCompany[selectedEntityId] : undefined) ?? shiftTemplates;

    // The chosen employee's company shifts from Libraries › Shifts (else its default shift), or a rest day.
    const libraryShifts: LibraryShift[] = activeShiftTemplates.length
        ? activeShiftTemplates
        : [
              {
                  id: 0,
                  code: 'DEFAULT',
                  name: activeDefaultShift.name,
                  start_time: activeDefaultShift.start,
                  end_time: activeDefaultShift.end,
                  break_minutes: activeDefaultShift.break_minutes ?? 60,
                  grace_minutes: activeDefaultShift.grace_minutes ?? 5,
                  color: null,
                  is_default: true,
              },
          ];
    const shiftPresets = [
        ...libraryShifts.map((s) => ({
            key: String(s.id),
            label: `${s.name} (${clock(s.start_time)} – ${clock(s.end_time)})${s.is_default ? ' · default' : ''}`,
            templateId: s.id ? String(s.id) : '',
            name: s.name,
            start: s.start_time.substring(0, 5),
            end: s.end_time.substring(0, 5),
            breakMinutes: s.break_minutes,
            graceMinutes: s.grace_minutes,
            isRest: false,
        })),
        {
            key: REST_PRESET,
            label: 'Scheduled Rest Day / Day Off',
            templateId: '',
            name: 'Rest Day',
            start: '',
            end: '',
            breakMinutes: 0,
            graceMinutes: 0,
            isRest: true,
        },
    ];
    // The preset matching the form: rest day, the library shift picked, or none (custom hours).
    const presetValue = formState.is_rest_day
        ? REST_PRESET
        : (shiftPresets.find(
              (p) => !p.isRest && p.templateId === formState.shift_template_id && p.start === formState.shift_start && p.end === formState.shift_end,
          )?.key ?? '');

    const handleNavigateWeek = (direction: 'prev' | 'next' | 'current') => {
        if (direction === 'current') {
            router.get('/employee-management/roster', {}, { preserveState: true });
            return;
        }

        const currentStart = new Date(weekStart);
        const deltaDays = direction === 'next' ? 7 : -7;
        currentStart.setDate(currentStart.getDate() + deltaDays);
        const newStartStr = currentStart.toISOString().split('T')[0];

        router.get('/employee-management/roster', { week_start: newStartStr }, { preserveState: true });
    };

    const handleOpenAssignModal = () => {
        const firstEmp = filteredEmployees[0] ?? employees[0];
        const empDefault = (firstEmp?.entity_id ? defaultShiftsByCompany[firstEmp.entity_id] : undefined) ?? defaultShift;
        setFormState({
            employee_id: firstEmp ? String(firstEmp.id) : '',
            roster_date: days[0]?.date || new Date().toISOString().split('T')[0],
            shift_template_id: empDefault.id ? String(empDefault.id) : '',
            shift_name: empDefault.name,
            shift_start: empDefault.start.substring(0, 5),
            shift_end: empDefault.end.substring(0, 5),
            break_minutes: empDefault.break_minutes ?? 60,
            grace_minutes: empDefault.grace_minutes ?? 5,
            is_rest_day: false,
            notes: '',
        });
        setIsShiftModalOpen(true);
    };

    const handleOpenCell = (employee: EmployeeInfo, date: string, shift: ShiftData) => {
        if (!canManageRoster) return;
        const empDefault = (employee.entity_id ? defaultShiftsByCompany[employee.entity_id] : undefined) ?? defaultShift;
        setFormState({
            employee_id: String(employee.id),
            roster_date: date,
            shift_template_id: shift.shift_template_id ? String(shift.shift_template_id) : '',
            shift_name: shift.shift_name || empDefault.name,
            shift_start: (shift.shift_start ?? empDefault.start).substring(0, 5),
            shift_end: (shift.shift_end ?? empDefault.end).substring(0, 5),
            break_minutes: shift.break_minutes ?? empDefault.break_minutes ?? 60,
            grace_minutes: shift.grace_minutes ?? empDefault.grace_minutes ?? 5,
            is_rest_day: shift.is_rest_day,
            notes: shift.notes || '',
        });
        setIsShiftModalOpen(true);
    };

    const handlePresetChange = (key: string) => {
        const found = shiftPresets.find((p) => p.key === key);
        if (found) {
            setFormState((prev) => ({
                ...prev,
                shift_template_id: found.templateId,
                shift_name: found.name,
                shift_start: found.start,
                shift_end: found.end,
                break_minutes: found.breakMinutes,
                grace_minutes: found.graceMinutes,
                is_rest_day: found.isRest,
            }));
        }
    };

    const handleSaveShift = async (e: React.FormEvent) => {
        e.preventDefault();
        const emp = employees.find((x) => String(x.id) === formState.employee_id);
        const ok = await confirm({
            title: 'Save this schedule?',
            description: `${emp ? `${emp.firstname} ${emp.lastname}` : 'The employee'} is scheduled ${formState.is_rest_day ? 'as a rest day' : `for ${formState.shift_start}–${formState.shift_end}`} on ${formState.roster_date}.`,
            confirmLabel: 'Save schedule',
        });
        if (!ok) return;
        setIsSubmitting(true);

        router.post('/employee-management/roster', formState, {
            onSuccess: () => {
                toast.success('Roster schedule updated.');
                setIsShiftModalOpen(false);
            },
            onError: () => toast.error('Failed to update roster.'),
            onFinish: () => setIsSubmitting(false),
        });
    };

    const handlePublishRoster = async () => {
        const scopeLabel = selectedCompany ? selectedCompany.name : companies.length > 1 ? 'all companies' : 'this company';
        const ok = await confirm({
            title: 'Publish this week’s roster?',
            description: `Schedules for ${scopeLabel} (${weekStart} to ${weekEnd}) become visible to employees in their portal.`,
            confirmLabel: 'Publish roster',
        });
        if (!ok) return;
        setIsSubmitting(true);
        router.post(
            '/employee-management/roster/publish',
            {
                week_start: weekStart,
                week_end: weekEnd,
                ...(selectedCompany ? { company_id: selectedCompany.id } : {}),
            },
            {
                onSuccess: () => toast.success('Weekly roster published to employee portal.'),
                onError: () => toast.error('Failed to publish roster.'),
                onFinish: () => setIsSubmitting(false),
            },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Shift & Roster Management" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <div>
                        <Heading
                            title="Shift & Roster Management"
                            description="Weekly shift schedules, clinic operating hours, and rest day assignments across your companies."
                        />
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" onClick={() => handleNavigateWeek('prev')} size="icon" title="Previous week">
                            <ChevronLeft className="h-4 w-4" />
                        </Button>
                        <Button variant="outline" onClick={() => handleNavigateWeek('current')} className="text-xs">
                            Current Week
                        </Button>
                        <Button variant="outline" onClick={() => handleNavigateWeek('next')} size="icon" title="Next week">
                            <ChevronRight className="h-4 w-4" />
                        </Button>

                        {canManageShifts && (
                            <Button variant="outline" asChild className="gap-1.5">
                                <Link href="/libraries/shifts">
                                    <Clock className="h-4 w-4" />
                                    Shifts
                                </Link>
                            </Button>
                        )}

                        {canManageRoster && (
                            <>
                                <Button variant="secondary" onClick={handlePublishRoster} disabled={isSubmitting} className="gap-1.5">
                                    <FileCheck2 className="h-4 w-4 text-emerald-600" />
                                    Publish Roster
                                </Button>

                                <Button onClick={handleOpenAssignModal} className="gap-1.5 shadow-sm">
                                    <Plus className="h-4 w-4" />
                                    Assign Shift
                                </Button>
                            </>
                        )}
                    </div>
                </div>

                {/* Week & Filter Bar */}
                <div className="bg-card flex flex-col gap-3 rounded-lg border p-3 shadow-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2">
                            <Calendar className="text-primary h-5 w-5" />
                            <span className="text-sm font-semibold">
                                Schedule Week: {days[0]?.fullDate} &mdash; {days[6]?.fullDate}
                            </span>
                        </div>
                        <div className="text-muted-foreground flex flex-wrap items-center gap-3 text-xs">
                            <span className="flex items-center gap-1">
                                <span className="h-2.5 w-2.5 rounded-full bg-emerald-500"></span> Active Shift
                            </span>
                            <span className="flex items-center gap-1">
                                <span className="h-2.5 w-2.5 rounded-full bg-amber-500"></span> Rest Day
                            </span>
                            <span className="flex items-center gap-1">
                                <span className="bg-primary h-2.5 w-2.5 rounded-full"></span> Today
                            </span>
                        </div>
                    </div>

                    <div className="flex flex-col gap-2 border-t pt-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-1 flex-wrap items-center gap-2">
                            <div className="relative w-full sm:w-64">
                                <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                                <Input
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder="Search employee, position, company…"
                                    className="h-9 pr-8 pl-8 text-sm"
                                />
                                {searchQuery && (
                                    <button
                                        type="button"
                                        onClick={() => setSearchQuery('')}
                                        className="text-muted-foreground hover:text-foreground absolute top-1/2 right-2 -translate-y-1/2"
                                        aria-label="Clear search"
                                    >
                                        <X className="size-3.5" />
                                    </button>
                                )}
                            </div>

                            {companies.length > 1 && (
                                <Select value={companyFilter} onValueChange={setCompanyFilter}>
                                    <SelectTrigger
                                        className={cn('h-9 w-full sm:w-56', companyFilter !== ALL_COMPANIES && 'border-primary/50')}
                                        aria-label="Filter by company"
                                    >
                                        <SelectValue placeholder="All companies" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL_COMPANIES}>
                                            <span className="inline-flex items-center gap-2">
                                                <Building2 className="text-muted-foreground size-3.5" />
                                                All companies ({rosterMatrix.length})
                                            </span>
                                        </SelectItem>
                                        {companies.map((c) => (
                                            <SelectItem key={c.id} value={String(c.id)}>
                                                <span className="inline-flex items-center gap-2">
                                                    <span className={cn('size-2 shrink-0 rounded-full', companyDot(companies, c.id))} aria-hidden />
                                                    <span>{c.name}</span>
                                                    <span className="text-muted-foreground text-xs">({companyCounts[c.id] ?? 0})</span>
                                                </span>
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}

                            {hasFilters && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="text-muted-foreground h-9 px-2.5 text-xs"
                                    onClick={() => {
                                        setCompanyFilter(ALL_COMPANIES);
                                        setSearchQuery('');
                                    }}
                                >
                                    <X className="size-3.5" />
                                    Clear filters
                                </Button>
                            )}
                        </div>

                        <p className="text-muted-foreground text-xs tabular-nums">
                            Showing <span className="text-foreground font-medium">{filteredMatrix.length}</span> of {rosterMatrix.length} employee
                            {rosterMatrix.length === 1 ? '' : 's'}
                        </p>
                    </div>
                </div>

                {/* Schedule Grid Table */}
                <Card className="border-border/80 shadow-xs">
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <Table className="min-w-[960px]">
                                <TableHeader>
                                    <TableRow className="bg-muted/40 hover:bg-muted/40">
                                        <TableHead className="bg-card border-border sticky left-0 z-10 w-[240px] border-r">Employee</TableHead>
                                        {days.map((d) => (
                                            <TableHead
                                                key={d.date}
                                                className={`text-center font-medium ${d.isToday ? 'bg-primary/10 text-primary font-bold' : ''}`}
                                            >
                                                <div className="text-xs uppercase">{d.dayName}</div>
                                                <div className="text-muted-foreground font-mono text-[11px]">{d.date.substring(5)}</div>
                                            </TableHead>
                                        ))}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {filteredMatrix.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={8} className="text-muted-foreground h-32 text-center">
                                                {hasFilters ? 'No employees match the current filters.' : 'No active employees found.'}
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        filteredMatrix.map(({ employee, shifts }) => (
                                            <TableRow key={employee.id} className="hover:bg-muted/20">
                                                <TableCell className="bg-card border-border sticky left-0 z-10 border-r font-medium">
                                                    <div className="text-xs font-semibold">{employee.name}</div>
                                                    {employee.position && (
                                                        <div className="text-muted-foreground truncate text-[11px]">{employee.position}</div>
                                                    )}
                                                    {employee.entity && (
                                                        <Badge
                                                            variant="outline"
                                                            className="mt-1 inline-flex max-w-[210px] items-center gap-1.5 px-1.5 py-0 text-[10px] font-medium"
                                                        >
                                                            <span
                                                                className={cn(
                                                                    'size-1.5 shrink-0 rounded-full',
                                                                    companyDot(companies, employee.entity_id ?? employee.entity.id),
                                                                )}
                                                                aria-hidden
                                                            />
                                                            <span className="truncate">{employee.entity.name}</span>
                                                        </Badge>
                                                    )}
                                                </TableCell>

                                                {days.map((day) => {
                                                    const shift = shifts[day.date];
                                                    const isRest = shift?.is_rest_day;

                                                    return (
                                                        <TableCell
                                                            key={day.date}
                                                            onClick={canManageRoster ? () => handleOpenCell(employee, day.date, shift) : undefined}
                                                            className={`p-2 text-center transition-colors ${
                                                                canManageRoster ? 'hover:bg-muted/40 cursor-pointer' : ''
                                                            } ${day.isToday ? 'bg-primary/5' : ''}`}
                                                        >
                                                            {isRest ? (
                                                                <div className="flex flex-col items-center justify-center rounded-md border border-amber-500/20 bg-amber-500/10 p-1.5 text-[11px] text-amber-700 dark:text-amber-400">
                                                                    <Coffee className="mb-0.5 h-3.5 w-3.5" />
                                                                    <span className="font-semibold">REST DAY</span>
                                                                </div>
                                                            ) : shift?.shift_start ? (
                                                                <div className="flex flex-col items-center justify-center rounded-md border border-emerald-500/20 bg-emerald-500/10 p-1.5 text-[11px] text-emerald-800 dark:text-emerald-300">
                                                                    <div className="max-w-[100px] truncate font-semibold">{shift.shift_name}</div>
                                                                    <div className="text-muted-foreground flex items-center gap-1 font-mono text-[10px]">
                                                                        <Clock className="h-3 w-3" />
                                                                        {shift.shift_start.substring(0, 5)} - {shift.shift_end?.substring(0, 5)}
                                                                    </div>
                                                                </div>
                                                            ) : canManageRoster ? (
                                                                <div className="border-border text-muted-foreground hover:border-primary/50 rounded-md border border-dashed p-2 text-[11px]">
                                                                    + Add Shift
                                                                </div>
                                                            ) : (
                                                                <span className="text-muted-foreground text-xs">—</span>
                                                            )}
                                                        </TableCell>
                                                    );
                                                })}
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>
                    </CardContent>
                </Card>
            </div>

            {/* Modal: Assign / Edit Shift */}
            {canManageRoster && (
                <Dialog open={isShiftModalOpen} onOpenChange={setIsShiftModalOpen}>
                    <DialogContent className="sm:max-w-xl">
                        <form onSubmit={handleSaveShift}>
                            <DialogHeader>
                                <DialogTitle>Assign Shift Schedule</DialogTitle>
                                <DialogDescription>Set roster working hours or mark rest day for this date.</DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-4 py-4">
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="employee_id" className="text-xs font-medium">
                                            Employee *
                                        </Label>
                                        <Select
                                            value={formState.employee_id}
                                            onValueChange={(val) => setFormState({ ...formState, employee_id: val })}
                                        >
                                            <SelectTrigger id="employee_id">
                                                <SelectValue placeholder="Select employee" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {employees.map((emp) => (
                                                    <SelectItem key={emp.id} value={String(emp.id)}>
                                                        {emp.firstname} {emp.lastname}
                                                        {emp.entity?.name ? (
                                                            <span className="text-muted-foreground"> · {emp.entity.name}</span>
                                                        ) : emp.position ? (
                                                            <span className="text-muted-foreground"> ({emp.position})</span>
                                                        ) : null}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="roster_date" className="text-xs font-medium">
                                            Date *
                                        </Label>
                                        <DatePicker
                                            id="roster_date"
                                            value={formState.roster_date}
                                            clearable={false}
                                            onChange={(val) => setFormState({ ...formState, roster_date: val })}
                                        />
                                    </div>
                                </div>

                                <div className="space-y-1.5">
                                    <Label className="text-xs font-medium">Shift</Label>
                                    <Select value={presetValue} onValueChange={handlePresetChange}>
                                        <SelectTrigger>
                                            <SelectValue placeholder="Custom hours" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {shiftPresets.map((p) => (
                                                <SelectItem key={p.key} value={p.key}>
                                                    {p.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {canManageShifts && (
                                        <p className="text-muted-foreground text-xs">
                                            Shifts come from{' '}
                                            <Link href="/libraries/shifts" className="underline underline-offset-2">
                                                Libraries › Shifts
                                            </Link>
                                            .
                                        </p>
                                    )}
                                </div>

                                <div className="border-border flex items-center justify-between rounded-lg border p-3">
                                    <div>
                                        <Label htmlFor="is_rest_day" className="font-semibold">
                                            Rest Day
                                        </Label>
                                        <p className="text-muted-foreground text-xs">Mark this day as employee’s scheduled rest day</p>
                                    </div>
                                    <Switch
                                        id="is_rest_day"
                                        checked={formState.is_rest_day}
                                        onCheckedChange={(checked) =>
                                            setFormState({
                                                ...formState,
                                                is_rest_day: checked,
                                                shift_name: checked ? 'Rest Day' : formState.shift_name,
                                                shift_template_id: checked ? '' : formState.shift_template_id,
                                            })
                                        }
                                    />
                                </div>

                                {!formState.is_rest_day && (
                                    <>
                                        <div className="space-y-1.5">
                                            <Label htmlFor="shift_name" className="text-xs font-medium">
                                                Shift Title *
                                            </Label>
                                            <Input
                                                id="shift_name"
                                                value={formState.shift_name}
                                                onChange={(e) => setFormState({ ...formState, shift_name: e.target.value })}
                                                required
                                            />
                                        </div>

                                        <div className="grid grid-cols-2 gap-4">
                                            <div className="space-y-1.5">
                                                <Label htmlFor="shift_start" className="text-xs font-medium">
                                                    Start Time *
                                                </Label>
                                                <TimePicker
                                                    id="shift_start"
                                                    value={formState.shift_start}
                                                    clearable={false}
                                                    onChange={(val) => setFormState({ ...formState, shift_start: val, shift_template_id: '' })}
                                                />
                                            </div>

                                            <div className="space-y-1.5">
                                                <Label htmlFor="shift_end" className="text-xs font-medium">
                                                    End Time *
                                                </Label>
                                                <TimePicker
                                                    id="shift_end"
                                                    value={formState.shift_end}
                                                    clearable={false}
                                                    onChange={(val) => setFormState({ ...formState, shift_end: val, shift_template_id: '' })}
                                                />
                                            </div>
                                        </div>
                                    </>
                                )}

                                <div className="space-y-1.5">
                                    <Label htmlFor="notes" className="text-xs font-medium">
                                        Notes / Coverage
                                    </Label>
                                    <Input
                                        id="notes"
                                        placeholder="e.g. Covering for clinic optometrist"
                                        value={formState.notes}
                                        onChange={(e) => setFormState({ ...formState, notes: e.target.value })}
                                    />
                                </div>
                            </div>

                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={() => setIsShiftModalOpen(false)} disabled={isSubmitting}>
                                    Cancel
                                </Button>
                                <Button type="submit" disabled={isSubmitting}>
                                    {isSubmitting ? 'Saving...' : 'Save Shift'}
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            )}
        </AppLayout>
    );
}
