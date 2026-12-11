'use client';

import * as React from 'react';
import { format } from 'date-fns';
import { CalendarIcon, X } from 'lucide-react';
import { Calendar } from '@/components/ui/calendar';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

const DEFAULT_FROM_YEAR = 1900;
const DEFAULT_TO_YEAR = new Date().getFullYear() + 10;

function parseIsoDate(iso?: string): Date | undefined {
    if (!iso) return undefined;
    if (iso.includes('T')) {
        const parsed = new Date(iso);
        if (!Number.isNaN(parsed.getTime())) {
            return new Date(parsed.getFullYear(), parsed.getMonth(), parsed.getDate());
        }
    }
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso);
    if (!match) return undefined;
    return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
}

type DatePickerProps = {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    className?: string;
    id?: string;
    disabled?: boolean;
    min?: string;
    max?: string;
    clearable?: boolean;
    fromYear?: number;
    toYear?: number;
};

export function DatePicker({
    value,
    onChange,
    placeholder = 'Pick a date',
    className,
    id,
    disabled,
    min,
    max,
    clearable = true,
    fromYear = DEFAULT_FROM_YEAR,
    toYear = DEFAULT_TO_YEAR,
}: DatePickerProps) {
    const [open, setOpen] = React.useState(false);
    const date = parseIsoDate(value);
    const minDate = parseIsoDate(min);
    const maxDate = parseIsoDate(max);

    const disabledDays = React.useMemo(() => {
        const matchers: Array<{ before: Date } | { after: Date }> = [];
        if (minDate) matchers.push({ before: minDate });
        if (maxDate) matchers.push({ after: maxDate });
        return matchers.length > 0 ? matchers : undefined;
    }, [min, max]);

    const handleSelect = (d: Date | undefined) => {
        if (!d) return;
        onChange(format(d, 'yyyy-MM-dd'));
        setOpen(false);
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
                        !date && 'text-muted-foreground',
                        className,
                    )}
                >
                    <span className="flex w-full items-center gap-2">
                        <CalendarIcon className="text-muted-foreground size-4 shrink-0" />
                        <span className="flex-1 truncate">
                            {date ? format(date, 'MMM d, yyyy') : placeholder}
                        </span>
                        {clearable && !disabled && date && (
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
                                aria-label="Clear date"
                            >
                                <X className="size-3.5" />
                            </span>
                        )}
                    </span>
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-auto p-0" align="start">
                <Calendar
                    mode="single"
                    selected={date}
                    onSelect={handleSelect}
                    defaultMonth={date ?? minDate ?? maxDate}
                    disabled={disabledDays}
                    captionLayout="dropdown"
                    fromYear={fromYear}
                    toYear={toYear}
                    initialFocus
                />
            </PopoverContent>
        </Popover>
    );
}
