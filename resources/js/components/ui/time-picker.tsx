'use client';

import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';
import { Clock, X } from 'lucide-react';
import * as React from 'react';

type Period = 'AM' | 'PM';

type ParsedTime = {
    hour12: number; // 1..12
    minute: number; // 0..59
    period: Period;
};

function parseTime(value?: string): ParsedTime | null {
    if (!value) return null;
    const match = /^(\d{1,2}):(\d{2})/.exec(value.trim());
    if (!match) return null;
    const h24 = Number(match[1]);
    const minute = Number(match[2]);
    if (Number.isNaN(h24) || Number.isNaN(minute) || h24 < 0 || h24 > 23 || minute < 0 || minute > 59) {
        return null;
    }
    const period: Period = h24 >= 12 ? 'PM' : 'AM';
    const hour12 = h24 % 12 === 0 ? 12 : h24 % 12;
    return { hour12, minute, period };
}

function to24Hour({ hour12, minute, period }: ParsedTime): string {
    const h24 = period === 'AM' ? (hour12 === 12 ? 0 : hour12) : hour12 === 12 ? 12 : hour12 + 12;
    return `${String(h24).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}

function format12Hour(parsed: ParsedTime): string {
    return `${parsed.hour12}:${String(parsed.minute).padStart(2, '0')} ${parsed.period}`;
}

const HOURS = [12, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];

type TimePickerProps = {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    className?: string;
    id?: string;
    disabled?: boolean;
    clearable?: boolean;
    minuteStep?: number;
};

export function TimePicker({
    value,
    onChange,
    placeholder = 'Pick a time',
    className,
    id,
    disabled,
    clearable = true,
    minuteStep = 1,
}: TimePickerProps) {
    const [open, setOpen] = React.useState(false);
    const parsed = parseTime(value);
    const minutes = React.useMemo(() => {
        const step = Math.max(1, Math.min(30, minuteStep));
        const list: number[] = [];
        for (let m = 0; m < 60; m += step) list.push(m);
        return list;
    }, [minuteStep]);

    const hourListRef = React.useRef<HTMLDivElement | null>(null);
    const minuteListRef = React.useRef<HTMLDivElement | null>(null);

    // Center the active hour/minute when the popover opens.
    React.useEffect(() => {
        if (!open) return;
        const raf = requestAnimationFrame(() => {
            hourListRef.current?.querySelector<HTMLElement>('[data-selected="true"]')?.scrollIntoView({ block: 'center' });
            minuteListRef.current?.querySelector<HTMLElement>('[data-selected="true"]')?.scrollIntoView({ block: 'center' });
        });
        return () => cancelAnimationFrame(raf);
    }, [open]);

    const update = (patch: Partial<ParsedTime>) => {
        const base: ParsedTime = parsed ?? { hour12: 9, minute: 0, period: 'AM' };
        onChange(to24Hour({ ...base, ...patch }));
    };

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button
                    id={id}
                    type="button"
                    variant="outline"
                    disabled={disabled}
                    className={cn(
                        'w-full justify-start px-2.5 text-left font-normal',
                        !parsed && 'text-muted-foreground',
                        className,
                    )}
                >
                    <span className="flex w-full items-center gap-2">
                        <Clock className="text-muted-foreground size-4 shrink-0" />
                        <span className="flex-1 truncate tabular-nums">
                            {parsed ? format12Hour(parsed) : placeholder}
                        </span>
                        {clearable && !disabled && parsed && (
                            <span
                                role="button"
                                tabIndex={0}
                                className="text-muted-foreground hover:text-foreground focus-visible:ring-ring/40 inline-flex size-5 shrink-0 cursor-pointer items-center justify-center rounded focus-visible:ring-2 focus-visible:outline-none"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={(e) => {
                                    e.stopPropagation();
                                    onChange('');
                                }}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' || e.key === ' ') {
                                        e.preventDefault();
                                        e.stopPropagation();
                                        onChange('');
                                    }
                                }}
                                aria-label="Clear time"
                            >
                                <X className="size-3.5" />
                            </span>
                        )}
                    </span>
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-auto p-3" align="start">
                <div className="flex items-stretch gap-2">
                    {/* Hours */}
                    <div className="flex flex-col">
                        <span className="text-muted-foreground mb-1.5 text-center text-[10px] font-semibold tracking-wider uppercase">
                            Hr
                        </span>
                        <div
                            ref={hourListRef}
                            className="flex h-48 w-12 flex-col gap-0.5 overflow-y-auto pr-0.5"
                            role="listbox"
                            aria-label="Hour"
                        >
                            {HOURS.map((h) => {
                                const selected = parsed?.hour12 === h;
                                return (
                                    <button
                                        key={h}
                                        type="button"
                                        role="option"
                                        aria-selected={selected}
                                        data-selected={selected || undefined}
                                        onClick={() => update({ hour12: h })}
                                        className={cn(
                                            'rounded-md py-1 text-center text-xs font-medium tabular-nums transition-colors',
                                            selected
                                                ? 'bg-primary text-primary-foreground'
                                                : 'hover:bg-accent hover:text-accent-foreground',
                                        )}
                                    >
                                        {String(h).padStart(2, '0')}
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {/* Minutes */}
                    <div className="flex flex-col border-l pl-2">
                        <span className="text-muted-foreground mb-1.5 text-center text-[10px] font-semibold tracking-wider uppercase">
                            Min
                        </span>
                        <div
                            ref={minuteListRef}
                            className="flex h-48 w-12 flex-col gap-0.5 overflow-y-auto pr-0.5"
                            role="listbox"
                            aria-label="Minute"
                        >
                            {minutes.map((m) => {
                                const selected = parsed?.minute === m;
                                return (
                                    <button
                                        key={m}
                                        type="button"
                                        role="option"
                                        aria-selected={selected}
                                        data-selected={selected || undefined}
                                        onClick={() => update({ minute: m })}
                                        className={cn(
                                            'rounded-md py-1 text-center text-xs font-medium tabular-nums transition-colors',
                                            selected
                                                ? 'bg-primary text-primary-foreground'
                                                : 'hover:bg-accent hover:text-accent-foreground',
                                        )}
                                    >
                                        {String(m).padStart(2, '0')}
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {/* AM / PM */}
                    <div className="flex flex-col border-l pl-2">
                        <span className="text-muted-foreground mb-1.5 text-center text-[10px] font-semibold tracking-wider uppercase">
                            AM/PM
                        </span>
                        <div className="flex w-12 flex-col gap-1">
                            {(['AM', 'PM'] as const).map((p) => {
                                const selected = parsed?.period === p;
                                return (
                                    <button
                                        key={p}
                                        type="button"
                                        onClick={() => update({ period: p })}
                                        className={cn(
                                            'rounded-md py-1.5 text-center text-xs font-medium transition-colors',
                                            selected
                                                ? 'bg-primary text-primary-foreground'
                                                : 'bg-muted/50 hover:bg-accent hover:text-accent-foreground',
                                        )}
                                    >
                                        {p}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                </div>

                <div className="mt-2.5 flex items-center justify-between gap-2 border-t pt-2">
                    {clearable && parsed ? (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="text-muted-foreground h-7 px-2 text-xs"
                            onClick={() => {
                                onChange('');
                                setOpen(false);
                            }}
                        >
                            Clear
                        </Button>
                    ) : (
                        <span className="text-muted-foreground text-[11px] tabular-nums">
                            {parsed ? format12Hour(parsed) : 'No time'}
                        </span>
                    )}
                    <Button type="button" size="sm" className="h-7 px-2.5 text-xs" onClick={() => setOpen(false)}>
                        Done
                    </Button>
                </div>
            </PopoverContent>
        </Popover>
    );
}
