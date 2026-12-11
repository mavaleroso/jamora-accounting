import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Printer } from 'lucide-react';
import * as React from 'react';

export type PrintableDay = {
    date: string;
    dayName: string;
    fullDate: string;
};

export type PrintableShift = {
    is_rest_day: boolean;
    duty_tag?: string | null;
    break_start?: string | null;
    shift_start: string | null;
};

export type PrintableEmployee = {
    id: number;
    schedule_group?: string;
    firstname?: string;
    lastname?: string;
    name: string;
    break_start?: string | null;
    weekly_breaks?: string[];
};

export type PrintableRow = {
    employee: PrintableEmployee;
    shifts: Record<string, PrintableShift>;
};

const MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

/** "11:00" -> "11:00-12:00", "12:00" -> "12:00-1:00", "13:00" -> "1:00-2:00" */
export function formatLunchWindow(startHHMM: string): string {
    const [hStr, mStr = '00'] = startHHMM.split(':');
    const h = Number(hStr);
    const m = Number(mStr);
    if (Number.isNaN(h)) return startHHMM;
    const endH = (h + 1) % 24;
    const fmt = (hr: number) => `${((hr + 11) % 12) + 1}:${String(m).padStart(2, '0')}`;
    return `${fmt(h)}-${fmt(endH)}`;
}

function dayHeaderParts(dateIso: string, dayName: string) {
    const [, m, d] = dateIso.split('-').map(Number);
    return {
        month: MONTHS[(m || 1) - 1] ?? '',
        day: String(d || ''),
        dow: dayName.toUpperCase(),
    };
}

function sheetName(emp: PrintableEmployee): string {
    if (emp.lastname && emp.firstname) {
        return `${emp.lastname}, ${emp.firstname}`.toUpperCase();
    }
    return emp.name.toUpperCase();
}

export function employeeLunchLines(row: PrintableRow): string[] {
    if (row.employee.weekly_breaks && row.employee.weekly_breaks.length > 0) {
        return row.employee.weekly_breaks.map(formatLunchWindow);
    }
    if (row.employee.break_start) {
        return [formatLunchWindow(row.employee.break_start)];
    }
    return ['—'];
}

export function PrintScheduleDialog({
    open,
    onOpenChange,
    days,
    rows,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    days: PrintableDay[];
    rows: PrintableRow[];
}) {
    const [checkedBy, setCheckedBy] = React.useState('JOSEPH LAWRENCE A. JAMORA');
    const [approvedBy, setApprovedBy] = React.useState('JOSEPH ALAN B. JAMORA');
    const [notice, setNotice] = React.useState('*SCHEDULE IS SUBJECT TO CHANGE UNTIL FURTHER NOTICE.');
    const sheetRef = React.useRef<HTMLDivElement>(null);

    const centroRows = React.useMemo(
        () => rows.filter((r) => (r.employee.schedule_group ?? 'CENTRO') !== 'ALJO'),
        [rows],
    );
    const aljoRows = React.useMemo(
        () => rows.filter((r) => r.employee.schedule_group === 'ALJO'),
        [rows],
    );

    const handlePrint = () => {
        const html = sheetRef.current?.innerHTML;
        if (!html) return;

        const win = window.open('', '_blank', 'width=1050,height=780');
        if (!win) {
            window.print();
            return;
        }

        win.document.write(`<!doctype html>
<html>
<head>
<meta charset="utf-8" />
<title>Weekly Schedule (${days[0]?.fullDate ?? ''} - ${days[6]?.fullDate ?? ''})</title>
<style>
    @page { size: landscape; margin: 12mm; }
    * { box-sizing: border-box; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; color: #111; background: #fff; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 12px; }
    th, td { border: 1.5px solid #222; padding: 5px 6px; text-align: center; vertical-align: middle; }
    .col-name { width: 22%; text-align: left; font-weight: 700; padding-left: 8px; }
    .col-lunch { width: 14%; font-weight: 700; }
    .hdr-centro { background: #7fb3d5; font-weight: 700; font-size: 13px; }
    .hdr-day { background: #d9d9d9; font-weight: 700; line-height: 1.2; }
    .hdr-lunch { background: #ffffff; font-weight: 700; line-height: 1.2; }
    .row-aljo-label { background: #ffd966; font-weight: 700; text-align: center; }
    .cell-duty { background: #92d050; }
    .check { font-size: 18px; font-weight: 700; line-height: 1; }
    .day-off { font-weight: 700; font-size: 11px; letter-spacing: 0.02em; }
    .lunch-line { display: block; line-height: 1.25; }
    .notice { margin-top: 6px; font-size: 11px; font-weight: 700; color: #b91c1c; }
    .sigs { display: flex; justify-content: space-between; margin-top: 22px; font-size: 12px; font-weight: 700; }
    .sig-name { text-decoration: underline; }
</style>
</head>
<body>${html}</body>
</html>`);
        win.document.close();
        win.focus();
        setTimeout(() => {
            win.print();
        }, 150);
    };

    const renderRow = (row: PrintableRow) => {
        const lunchLines = employeeLunchLines(row);
        return (
            <tr key={row.employee.id}>
                <td className="col-name border border-neutral-800 px-2 py-1 text-left text-xs font-bold">
                    {sheetName(row.employee)}
                </td>
                {days.map((day) => {
                    const shift = row.shifts[day.date];
                    const isRest = shift?.is_rest_day ?? false;
                    const isDuty = !isRest && Boolean(shift?.duty_tag);
                    return (
                        <td
                            key={day.date}
                            className={`border border-neutral-800 px-1 py-1 text-center ${
                                isDuty ? 'cell-duty bg-[#92d050]' : ''
                            }`}
                        >
                            {isRest ? (
                                <span className="day-off text-[11px] font-bold tracking-tight">DAY-OFF</span>
                            ) : (
                                <span className="check text-base leading-none font-bold">✓</span>
                            )}
                        </td>
                    );
                })}
                <td className="col-lunch border border-neutral-800 px-1.5 py-1 text-center text-xs font-bold">
                    {lunchLines.map((line, i) => (
                        <span key={i} className="lunch-line block leading-tight">
                            {line}
                        </span>
                    ))}
                </td>
            </tr>
        );
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-5xl">
                <DialogHeader>
                    <DialogTitle>Printable Weekly Schedule Sheet</DialogTitle>
                    <DialogDescription>
                        Preview and print or save as PDF ({days[0]?.fullDate} – {days[6]?.fullDate}).
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-3 sm:grid-cols-3">
                    <div className="space-y-1">
                        <Label htmlFor="checked_by" className="text-xs">
                            Checked By
                        </Label>
                        <Input id="checked_by" value={checkedBy} onChange={(e) => setCheckedBy(e.target.value)} className="h-8 text-xs" />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="approved_by" className="text-xs">
                            Approved By
                        </Label>
                        <Input id="approved_by" value={approvedBy} onChange={(e) => setApprovedBy(e.target.value)} className="h-8 text-xs" />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="schedule_notice" className="text-xs">
                            Footer Notice
                        </Label>
                        <Input id="schedule_notice" value={notice} onChange={(e) => setNotice(e.target.value)} className="h-8 text-xs" />
                    </div>
                </div>

                {/* Printable Sheet Preview */}
                <div className="overflow-x-auto rounded-lg border bg-white p-4 text-neutral-900 shadow-xs">
                    <div ref={sheetRef}>
                        <table className="w-full border-collapse text-center text-xs">
                            <thead>
                                <tr>
                                    <th className="hdr-centro col-name w-[22%] border border-neutral-800 bg-[#7fb3d5] px-2 py-2 text-center text-xs font-bold">
                                        CENTRO
                                    </th>
                                    {days.map((d) => {
                                        const parts = dayHeaderParts(d.date, d.dayName);
                                        return (
                                            <th
                                                key={d.date}
                                                className="hdr-day border border-neutral-800 bg-[#d9d9d9] px-1 py-1.5 text-center text-[11px] leading-tight font-bold"
                                            >
                                                <div>{parts.month}</div>
                                                <div>{parts.day}</div>
                                                <div>{parts.dow}</div>
                                            </th>
                                        );
                                    })}
                                    <th className="hdr-lunch col-lunch w-[14%] border border-neutral-800 bg-white px-2 py-1.5 text-center text-[11px] leading-tight font-bold">
                                        <div>LUNCH</div>
                                        <div>BREAK</div>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {centroRows.map(renderRow)}
                                {aljoRows.length > 0 && (
                                    <>
                                        <tr>
                                            <td className="row-aljo-label border border-neutral-800 bg-[#ffd966] px-2 py-1 text-center text-xs font-bold">
                                                ALJO
                                            </td>
                                            {days.map((d) => (
                                                <td key={d.date} className="border border-neutral-800 px-1 py-1" />
                                            ))}
                                            <td className="border border-neutral-800 px-1 py-1" />
                                        </tr>
                                        {aljoRows.map(renderRow)}
                                    </>
                                )}
                            </tbody>
                        </table>

                        {notice && <div className="notice mt-1.5 text-[11px] font-bold text-red-700">{notice}</div>}

                        <div className="sigs mt-5 flex flex-wrap justify-between gap-4 text-xs font-bold">
                            <div>
                                CHECKED BY: <span className="sig-name underline">{checkedBy}</span>
                            </div>
                            <div>
                                APPROVED BY: <span className="sig-name underline">{approvedBy}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                        Close
                    </Button>
                    <Button type="button" onClick={handlePrint} className="gap-1.5">
                        <Printer className="h-4 w-4" />
                        Print / Save PDF
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
