import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { type NavGroup, useNavGroups } from '@/hooks/use-nav-groups';
import AppLayout from '@/layouts/app-layout';
import { formatPhpCurrency } from '@/lib/currency';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ActivityIcon,
    AlertTriangleIcon,
    ArrowRightIcon,
    ArrowUpRightIcon,
    BanknoteIcon,
    BarChart3Icon,
    BookOpenIcon,
    Building2Icon,
    CalendarCheckIcon,
    CalendarDaysIcon,
    CalendarRangeIcon,
    CheckCircle2Icon,
    ClockIcon,
    CreditCardIcon,
    FileSpreadsheetIcon,
    LandmarkIcon,
    LayersIcon,
    LayoutGridIcon,
    Link2Icon,
    type LucideIcon,
    OctagonAlertIcon,
    PackageIcon,
    ReceiptIcon,
    RefreshCwIcon,
    ScaleIcon,
    ShieldCheckIcon,
    ShieldIcon,
    TrendingDownIcon,
    TrendingUpIcon,
    UsersIcon,
    WalletIcon,
} from 'lucide-react';
import { useEffect, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Overview', href: '/overview' }];

type Tone = 'default' | 'warning' | 'danger' | 'success';

type Metric = {
    label: string;
    value: number | string | null;
    format: 'number' | 'currency' | 'text';
    tone: Tone;
    href: string | null;
    hint: string | null;
};

type VisibleModule = {
    group: NavGroup;
    metrics: Metric[];
};

type OverviewProps = SharedData & {
    // Deferred: undefined until the metrics finish loading after the first render.
    modules?: Record<string, Metric[]>;
};

type AlertItem = {
    group: NavGroup;
    metric: Metric;
};

type HighlightMetric = {
    group: NavGroup;
    metric: Metric;
    accent: 'navy' | 'emerald' | 'amber' | 'rose' | 'sky';
};

/** Priority order for the top executive KPI strip (up to 4 cards). */
const HIGHLIGHT_PRIORITY: Array<{ label: string; accent: HighlightMetric['accent'] }> = [
    { label: 'Revenue MTD', accent: 'emerald' },
    { label: 'Expenses MTD', accent: 'rose' },
    { label: 'Net income MTD', accent: 'navy' },
    { label: 'Receivables', accent: 'sky' },
    { label: 'Payables', accent: 'amber' },
    { label: 'Revenue YTD', accent: 'emerald' },
    { label: 'Open deposits', accent: 'sky' },
    { label: 'Latest payroll', accent: 'navy' },
];

const QUICK_LINK_CANDIDATES: Array<{ label: string; href: string; icon: LucideIcon }> = [
    { label: 'Financial Dashboard', href: '/accounting/dashboard', icon: LayoutGridIcon },
    { label: 'Sales Invoices', href: '/billing/invoices', icon: ReceiptIcon },
    { label: 'Journal Entries', href: '/accounting/journal-entries', icon: BookOpenIcon },
    { label: 'Reports', href: '/reports', icon: BarChart3Icon },
];

const highlightStyles: Record<HighlightMetric['accent'], { bar: string; iconBg: string }> = {
    navy: { bar: 'before:bg-primary', iconBg: 'bg-primary/10 text-primary' },
    emerald: { bar: 'before:bg-emerald-500', iconBg: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400' },
    amber: { bar: 'before:bg-amber-500', iconBg: 'bg-amber-500/10 text-amber-600 dark:text-amber-400' },
    rose: { bar: 'before:bg-rose-500', iconBg: 'bg-rose-500/10 text-rose-600 dark:text-rose-400' },
    sky: { bar: 'before:bg-sky-500', iconBg: 'bg-sky-500/10 text-sky-600 dark:text-sky-400' },
};

const toneText: Record<Tone, string> = {
    default: 'text-foreground',
    warning: 'text-amber-600 dark:text-amber-400',
    danger: 'text-red-600 dark:text-red-400',
    success: 'text-emerald-600 dark:text-emerald-400',
};

function formatValue(metric: Metric): string {
    if (metric.value == null) return '—';
    if (metric.format === 'currency') return formatPhpCurrency(metric.value);
    if (metric.format === 'number') return Number(metric.value).toLocaleString('en-PH');
    return String(metric.value);
}

/** Something to act on: a warning or danger figure that is not zero. */
function isAlert(metric: Metric): boolean {
    if (metric.tone !== 'warning' && metric.tone !== 'danger') return false;
    return metric.format === 'text' || Number(metric.value) > 0;
}

function metricIcon(metric: Metric): LucideIcon {
    const label = metric.label.toLowerCase();
    if (label.includes('revenue')) return TrendingUpIcon;
    if (label.includes('expense')) return TrendingDownIcon;
    if (label.includes('net income')) return FileSpreadsheetIcon;
    if (label.includes('receivable') || label.includes('invoice')) return ReceiptIcon;
    if (label.includes('payable') || label.includes('bill')) return CreditCardIcon;
    if (label.includes('deposit')) return WalletIcon;
    if (label.includes('payroll')) return BanknoteIcon;
    if (label.includes('bank') || label.includes('account') || label.includes('uncleared')) return LandmarkIcon;
    if (label.includes('reconcil')) return ScaleIcon;
    if (label.includes('period')) return CalendarRangeIcon;
    if (label.includes('pos') || label.includes('optical')) return Link2Icon;
    if (label.includes('movement') || label.includes('inventory')) return PackageIcon;
    if (label.includes('employee') || label.includes('partner') || label.includes('user')) return UsersIcon;
    if (label.includes('vendor')) return Building2Icon;
    if (label.includes('leave') || label.includes('attendance')) return ClockIcon;
    if (label.includes('filing') || label.includes('compliance')) return ShieldCheckIcon;
    if (label.includes('role')) return ShieldIcon;
    if (label.includes('activity')) return ActivityIcon;
    if (label.includes('cost center') || label.includes('tax')) return LayersIcon;
    return metric.format === 'currency' ? BanknoteIcon : CalendarCheckIcon;
}

function greetingFor(hour: number): string {
    if (hour < 12) return 'Good morning';
    if (hour < 18) return 'Good afternoon';
    return 'Good evening';
}

/** Greeting and date are computed after mount so server and browser renders always match. */
function useGreeting() {
    const [state, setState] = useState<{ greeting: string; date: string } | null>(null);

    useEffect(() => {
        const now = new Date();
        setState({
            greeting: greetingFor(now.getHours()),
            date: now.toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }),
        });
    }, []);

    return state;
}

const hrefOf = (href: NavGroup['items'][number]['href']) => (typeof href === 'string' ? href : href.url);
const pathOf = (href: string) => href.split('?')[0];

function visibleModules(groups: NavGroup[], modules: Record<string, Metric[]>): VisibleModule[] {
    const allowed = new Set(groups.flatMap((group) => group.items.map((item) => hrefOf(item.href))));

    return groups
        .map((group) => ({
            group,
            metrics: (modules[group.title] ?? []).filter((metric) => !metric.href || allowed.has(pathOf(metric.href))),
        }))
        .filter(({ metrics }) => metrics.length > 0);
}

function alertsOf(modules: VisibleModule[]): AlertItem[] {
    return modules
        .flatMap(({ group, metrics }) => metrics.filter(isAlert).map((metric) => ({ group, metric })))
        .sort((a, b) => Number(b.metric.tone === 'danger') - Number(a.metric.tone === 'danger'));
}

function pickHighlights(modules: VisibleModule[]): { highlights: HighlightMetric[]; highlightKeys: Set<string> } {
    const byLabel = new Map<string, { group: NavGroup; metric: Metric }>();
    for (const mod of modules) {
        for (const metric of mod.metrics) {
            if (!isAlert(metric) && metric.format === 'currency' && !byLabel.has(metric.label)) {
                byLabel.set(metric.label, { group: mod.group, metric });
            }
        }
    }

    const highlights: HighlightMetric[] = [];
    const highlightKeys = new Set<string>();

    for (const candidate of HIGHLIGHT_PRIORITY) {
        if (highlights.length >= 4) break;
        const found = byLabel.get(candidate.label);
        if (found) {
            const accent =
                found.metric.tone === 'danger'
                    ? 'rose'
                    : found.metric.tone === 'success'
                      ? 'emerald'
                      : candidate.accent;
            highlights.push({ ...found, accent });
            highlightKeys.add(`${found.group.title}::${found.metric.label}`);
        }
    }

    return { highlights, highlightKeys };
}

function HeroBanner({
    waiting,
    criticalCount,
    currentPeriod,
    quickLinks,
    refreshing,
    onRefresh,
}: {
    waiting?: number;
    criticalCount: number;
    currentPeriod?: Metric;
    quickLinks: Array<{ label: string; href: string; icon: LucideIcon }>;
    refreshing: boolean;
    onRefresh: () => void;
}) {
    const { auth, entity } = usePage<OverviewProps>().props;
    const greeting = useGreeting();
    const firstName = auth?.user?.name?.split(' ')[0];

    let headline = 'Your operational & financial pulse';
    if (waiting === 0) headline = 'All clear across your modules';
    else if (waiting !== undefined) {
        headline = `${waiting} ${waiting === 1 ? 'item requires' : 'items require'} your attention`;
    }

    return (
        <section className="relative overflow-hidden rounded-2xl border border-border/70 bg-gradient-to-br from-sidebar via-sidebar to-primary/90 p-5 text-sidebar-foreground shadow-sm sm:p-6">
            {/* Subtle decorative gold glow */}
            <div
                aria-hidden
                className="pointer-events-none absolute -top-20 -right-20 size-64 rounded-full bg-sidebar-primary/15 blur-3xl"
            />
            <div
                aria-hidden
                className="pointer-events-none absolute inset-x-0 top-0 h-0.5 bg-gradient-to-r from-sidebar-primary/80 via-sidebar-primary/30 to-transparent"
            />

            <div className="relative flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
                <div className="space-y-2.5">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-xs font-medium tracking-wide text-sidebar-foreground/75">
                            {greeting?.greeting ?? 'Welcome back'}
                            {firstName ? `, ${firstName}` : ''}
                        </span>
                        <span className="text-sidebar-foreground/30">•</span>
                        {waiting === undefined ? (
                            <span className="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-2.5 py-0.5 text-[11px] font-medium text-sidebar-foreground/80">
                                <span className="size-1.5 animate-pulse rounded-full bg-sidebar-primary" />
                                Syncing live figures…
                            </span>
                        ) : waiting === 0 ? (
                            <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/15 px-2.5 py-0.5 text-[11px] font-medium text-emerald-300 ring-1 ring-emerald-400/25">
                                <span className="size-1.5 rounded-full bg-emerald-400" />
                                All caught up
                            </span>
                        ) : (
                            <span
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-medium ring-1',
                                    criticalCount > 0
                                        ? 'bg-red-500/20 text-red-200 ring-red-400/30'
                                        : 'bg-amber-500/20 text-amber-200 ring-amber-400/30',
                                )}
                            >
                                <span
                                    className={cn(
                                        'size-1.5 rounded-full',
                                        criticalCount > 0 ? 'bg-red-400' : 'bg-amber-400',
                                    )}
                                />
                                {criticalCount > 0 ? `${criticalCount} urgent` : `${waiting} pending review`}
                            </span>
                        )}
                    </div>

                    <h1 className="text-2xl font-semibold tracking-tight text-white sm:text-3xl">{headline}</h1>

                    <div className="flex flex-wrap items-center gap-2 pt-0.5 text-xs text-sidebar-foreground/80">
                        <span className="inline-flex items-center gap-1.5 rounded-md bg-white/8 px-2.5 py-1 ring-1 ring-white/10">
                            <CalendarDaysIcon className="size-3.5 text-sidebar-primary" />
                            {greeting?.date ?? <span className="inline-block h-3.5 w-32 animate-pulse rounded bg-white/15" />}
                        </span>
                        {entity?.current && (
                            <span className="inline-flex items-center gap-1.5 rounded-md bg-white/8 px-2.5 py-1 ring-1 ring-white/10">
                                <Building2Icon className="size-3.5 text-sidebar-primary" />
                                {entity.current.name}
                            </span>
                        )}
                        {currentPeriod && (
                            <Link
                                href={currentPeriod.href ?? '/accounting/periods'}
                                prefetch
                                className="inline-flex items-center gap-1.5 rounded-md bg-white/8 px-2.5 py-1 ring-1 ring-white/10 transition-colors hover:bg-white/15"
                            >
                                <CalendarRangeIcon className="size-3.5 text-sidebar-primary" />
                                <span>{formatValue(currentPeriod)}</span>
                                {currentPeriod.hint && <span className="text-sidebar-foreground/60">({currentPeriod.hint})</span>}
                            </Link>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {quickLinks.map((item) => (
                        <Button
                            key={item.href}
                            asChild
                            size="sm"
                            variant="secondary"
                            className="h-8 border border-white/15 bg-white/10 text-xs font-medium text-white shadow-none hover:bg-white/20"
                        >
                            <Link href={item.href} prefetch>
                                <item.icon className="size-3.5 text-sidebar-primary" />
                                {item.label}
                            </Link>
                        </Button>
                    ))}
                    <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        onClick={onRefresh}
                        disabled={refreshing}
                        aria-label="Refresh overview figures"
                        className="h-8 border border-white/15 bg-white/10 px-2.5 text-xs text-white shadow-none hover:bg-white/20"
                    >
                        <RefreshCwIcon className={cn('size-3.5', refreshing && 'animate-spin')} />
                        <span className="hidden sm:inline">Refresh</span>
                    </Button>
                </div>
            </div>
        </section>
    );
}

function FinancialHighlights({
    highlights,
    loading,
}: {
    highlights: HighlightMetric[];
    loading: boolean;
}) {
    if (loading) {
        return (
            <section aria-label="Key financial figures" className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {Array.from({ length: 4 }).map((_, i) => (
                    <Skeleton key={i} className="h-[116px] rounded-xl" />
                ))}
            </section>
        );
    }

    if (highlights.length === 0) return null;

    // If both Revenue MTD and Expenses MTD are present, compute operating margin for contextual insight.
    const revMtd = highlights.find((h) => h.metric.label === 'Revenue MTD')?.metric.value;
    const expMtd = highlights.find((h) => h.metric.label === 'Expenses MTD')?.metric.value;
    const marginPct =
        revMtd != null && expMtd != null && Number(revMtd) > 0
            ? Math.round(((Number(revMtd) - Number(expMtd)) / Number(revMtd)) * 100)
            : null;

    return (
        <section aria-labelledby="highlights-heading" className="space-y-3">
            <div className="flex items-center justify-between">
                <h2 id="highlights-heading" className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                    Key Financial Figures
                </h2>
                {marginPct !== null && (
                    <span className="text-muted-foreground text-xs">
                        MTD Margin:{' '}
                        <span
                            className={cn(
                                'font-mono font-semibold tabular-nums',
                                marginPct >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-red-600 dark:text-red-400',
                            )}
                        >
                            {marginPct}%
                        </span>
                    </span>
                )}
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {highlights.map(({ group, metric, accent }) => {
                    const Icon = metricIcon(metric);
                    const style = highlightStyles[accent];
                    const card = (
                        <Card
                            className={cn(
                                'group border-border/60 relative h-full gap-2 overflow-hidden py-4 shadow-xs transition-all duration-200',
                                "before:absolute before:inset-y-0 before:left-0 before:w-1 before:content-['']",
                                style.bar,
                                metric.href && 'hover:border-primary/40 hover:-translate-y-0.5 hover:shadow-md',
                            )}
                        >
                            <CardHeader className="flex flex-row items-center justify-between space-y-0 px-5 pb-0">
                                <CardTitle className="text-muted-foreground text-xs font-semibold tracking-wide uppercase">
                                    {metric.label}
                                </CardTitle>
                                <div className={cn('rounded-lg p-2', style.iconBg)}>
                                    <Icon className="size-4" />
                                </div>
                            </CardHeader>
                            <CardContent className="px-5 pt-1">
                                <div
                                    className={cn(
                                        'truncate font-mono text-2xl font-bold tracking-tight tabular-nums',
                                        metric.tone !== 'default' ? toneText[metric.tone] : 'text-foreground',
                                    )}
                                    title={formatValue(metric)}
                                >
                                    {formatValue(metric)}
                                </div>
                                <div className="text-muted-foreground mt-2 flex items-center justify-between gap-2 text-xs">
                                    <span className="truncate">{metric.hint ?? group.title}</span>
                                    {metric.href && (
                                        <ArrowUpRightIcon className="size-3.5 shrink-0 opacity-50 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:opacity-100" />
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                    );

                    return metric.href ? (
                        <Link key={`${group.title}-${metric.label}`} href={metric.href} prefetch className="block">
                            {card}
                        </Link>
                    ) : (
                        <div key={`${group.title}-${metric.label}`}>{card}</div>
                    );
                })}
            </div>
        </section>
    );
}

function ActionQueue({ alerts }: { alerts?: AlertItem[] }) {
    if (!alerts) {
        return (
            <section className="space-y-3">
                <Skeleton className="h-4 w-36" />
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                    {Array.from({ length: 2 }).map((_, i) => (
                        <Skeleton key={i} className="h-[78px] rounded-xl" />
                    ))}
                </div>
            </section>
        );
    }

    if (alerts.length === 0) {
        return (
            <div className="flex items-center justify-between gap-3 rounded-xl border border-emerald-500/25 bg-emerald-500/5 px-4 py-3.5 text-sm text-emerald-700 dark:text-emerald-400">
                <div className="flex items-center gap-2.5">
                    <div className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-emerald-500/15">
                        <CheckCircle2Icon className="size-4" />
                    </div>
                    <div>
                        <p className="font-medium">No pending action items</p>
                        <p className="text-xs text-emerald-700/75 dark:text-emerald-400/75">
                            Overdue items, approvals, and exceptions are all cleared right now.
                        </p>
                    </div>
                </div>
            </div>
        );
    }

    const dangerCount = alerts.filter((a) => a.metric.tone === 'danger').length;
    const warningCount = alerts.length - dangerCount;

    return (
        <section aria-labelledby="inbox-heading" className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <h2 id="inbox-heading" className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                        Needs Attention
                    </h2>
                    <Badge variant="secondary" className="h-5 rounded-full px-2 font-mono text-[11px] tabular-nums">
                        {alerts.length}
                    </Badge>
                </div>
                <div className="flex items-center gap-2 text-xs">
                    {dangerCount > 0 && (
                        <span className="inline-flex items-center gap-1 rounded-full bg-red-500/10 px-2.5 py-0.5 font-medium text-red-600 dark:text-red-400">
                            <span className="size-1.5 rounded-full bg-red-500" />
                            {dangerCount} urgent
                        </span>
                    )}
                    {warningCount > 0 && (
                        <span className="inline-flex items-center gap-1 rounded-full bg-amber-500/10 px-2.5 py-0.5 font-medium text-amber-700 dark:text-amber-400">
                            <span className="size-1.5 rounded-full bg-amber-500" />
                            {warningCount} pending
                        </span>
                    )}
                </div>
            </div>

            <ul className="grid grid-cols-1 gap-3 md:grid-cols-2">
                {alerts.map(({ group, metric }) => {
                    const isDanger = metric.tone === 'danger';
                    const Icon = isDanger ? OctagonAlertIcon : AlertTriangleIcon;

                    const inner = (
                        <div
                            className={cn(
                                'group relative flex items-center gap-3.5 overflow-hidden rounded-xl border bg-card p-4 shadow-xs transition-all duration-150',
                                "before:absolute before:inset-y-0 before:left-0 before:w-1 before:content-['']",
                                isDanger
                                    ? 'border-red-500/25 before:bg-red-500 hover:border-red-500/45 hover:bg-red-500/[0.03]'
                                    : 'border-amber-500/25 before:bg-amber-500 hover:border-amber-500/45 hover:bg-amber-500/[0.03]',
                            )}
                        >
                            <div
                                className={cn(
                                    'flex size-10 shrink-0 items-center justify-center rounded-lg',
                                    isDanger
                                        ? 'bg-red-500/10 text-red-600 dark:text-red-400'
                                        : 'bg-amber-500/10 text-amber-600 dark:text-amber-400',
                                )}
                            >
                                <Icon className="size-5" />
                            </div>

                            <div className="min-w-0 flex-1">
                                <div className="flex items-center gap-2">
                                    <span className="truncate text-sm font-semibold text-foreground">{metric.label}</span>
                                    <span className="text-muted-foreground hidden shrink-0 rounded bg-muted px-1.5 py-0.5 text-[10px] font-medium sm:inline">
                                        {group.title}
                                    </span>
                                </div>
                                <p className="text-muted-foreground mt-0.5 truncate text-xs">
                                    {metric.hint ?? `Review in ${group.title}`}
                                </p>
                            </div>

                            <div className="flex shrink-0 items-center gap-2">
                                <span
                                    className={cn(
                                        'font-mono text-xl font-bold tabular-nums',
                                        isDanger ? 'text-red-600 dark:text-red-400' : 'text-amber-600 dark:text-amber-400',
                                    )}
                                >
                                    {formatValue(metric)}
                                </span>
                                {metric.href && (
                                    <ArrowUpRightIcon className="text-muted-foreground size-4 opacity-60 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:opacity-100" />
                                )}
                            </div>
                        </div>
                    );

                    return (
                        <li key={`${group.title}-${metric.label}`}>
                            {metric.href ? (
                                <Link href={metric.href} prefetch className="block">
                                    {inner}
                                </Link>
                            ) : (
                                inner
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

function ModuleMetricRow({ metric }: { metric: Metric }) {
    const Icon = metricIcon(metric);
    const isCurrency = metric.format === 'currency';
    const isText = metric.format === 'text';

    const content = (
        <div
            className={cn(
                'group flex items-center justify-between gap-3 rounded-lg px-3 py-2.5 transition-colors',
                metric.href ? 'hover:bg-muted/70' : '',
            )}
        >
            <div className="flex min-w-0 items-center gap-3">
                <div className="bg-muted/80 text-muted-foreground group-hover:bg-primary/10 group-hover:text-primary flex size-8 shrink-0 items-center justify-center rounded-md transition-colors">
                    <Icon className="size-4" />
                </div>
                <div className="min-w-0">
                    <p className="truncate text-sm font-medium text-foreground">{metric.label}</p>
                    {metric.hint && <p className="text-muted-foreground truncate text-xs">{metric.hint}</p>}
                </div>
            </div>

            <div className="flex shrink-0 items-center gap-2">
                {isText ? (
                    <Badge variant="secondary" className="font-medium">
                        {formatValue(metric)}
                    </Badge>
                ) : (
                    <span
                        className={cn(
                            'text-right font-semibold tabular-nums',
                            isCurrency ? 'font-mono text-sm sm:text-base' : 'font-mono text-base',
                            toneText[metric.tone],
                        )}
                    >
                        {formatValue(metric)}
                    </span>
                )}
                {metric.href && (
                    <ArrowRightIcon className="text-muted-foreground size-3.5 opacity-0 transition-all group-hover:translate-x-0.5 group-hover:opacity-100" />
                )}
            </div>
        </div>
    );

    return metric.href ? (
        <Link href={metric.href} prefetch className="block">
            {content}
        </Link>
    ) : (
        content
    );
}

function ModuleBentoGrid({ modules }: { modules?: VisibleModule[] }) {
    if (!modules) {
        return (
            <section className="space-y-3">
                <Skeleton className="h-4 w-32" />
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    {Array.from({ length: 4 }).map((_, i) => (
                        <Skeleton key={i} className="h-[220px] rounded-xl" />
                    ))}
                </div>
            </section>
        );
    }

    const directoryTitles = new Set(['Libraries', 'Setup']);
    const operationalModules = modules.filter((m) => !directoryTitles.has(m.group.title));
    const directoryModules = modules.filter((m) => directoryTitles.has(m.group.title));
    const directoryMetrics = directoryModules.flatMap((m) => m.metrics);
    const DirectoryIcon = directoryModules[0]?.group.icon;

    return (
        <div className="space-y-6">
            {operationalModules.length > 0 && (
                <section aria-labelledby="modules-heading" className="space-y-3">
                    <h2 id="modules-heading" className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                        Workspace Modules
                    </h2>
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                        {operationalModules.map(({ group, metrics }) => {
                            const primaryHref = group.hub
                                ? hrefOf(group.hub.href)
                                : group.items[0]
                                  ? hrefOf(group.items[0].href)
                                  : null;

                            return (
                                <Card
                                    key={group.title}
                                    className="border-border/60 flex flex-col gap-0 overflow-hidden py-0 shadow-xs"
                                >
                                    <CardHeader className="border-border/50 bg-muted/30 flex flex-row items-center justify-between space-y-0 border-b px-5 py-3.5">
                                        <div className="flex items-center gap-2.5">
                                            <div className="bg-primary/10 text-primary flex size-7 items-center justify-center rounded-md">
                                                <group.icon className="size-4" />
                                            </div>
                                            <CardTitle className="text-sm font-semibold">{group.title}</CardTitle>
                                        </div>
                                        {primaryHref && (
                                            <Link
                                                href={primaryHref}
                                                prefetch
                                                className="text-muted-foreground hover:text-primary inline-flex items-center gap-1 text-xs font-medium transition-colors"
                                            >
                                                Open
                                                <ArrowUpRightIcon className="size-3.5" />
                                            </Link>
                                        )}
                                    </CardHeader>
                                    <CardContent className="divide-border/40 flex-1 divide-y p-2">
                                        {metrics.map((metric) => (
                                            <div key={metric.label} className="py-0.5 first:pt-0 last:pb-0">
                                                <ModuleMetricRow metric={metric} />
                                            </div>
                                        ))}
                                    </CardContent>
                                </Card>
                            );
                        })}
                    </div>
                </section>
            )}

            {directoryMetrics.length > 0 && DirectoryIcon && (
                <section aria-labelledby="setup-heading" className="space-y-3">
                    <div className="flex items-center gap-2">
                        <DirectoryIcon className="text-muted-foreground size-3.5" />
                        <h2 id="setup-heading" className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                            Libraries &amp; Setup
                        </h2>
                    </div>

                    <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-7">
                        {directoryMetrics.map((metric) => {
                            const Icon = metricIcon(metric);
                            const tile = (
                                <div
                                    className={cn(
                                        'group border-border/60 bg-card flex items-center justify-between gap-2 rounded-xl border px-3.5 py-3 shadow-xs transition-all',
                                        metric.href && 'hover:border-primary/40 hover:bg-muted/40',
                                    )}
                                >
                                    <div className="min-w-0">
                                        <p className="text-muted-foreground truncate text-xs">{metric.label}</p>
                                        <p className="mt-0.5 font-mono text-lg font-semibold tabular-nums text-foreground">
                                            {formatValue(metric)}
                                        </p>
                                    </div>
                                    <div className="bg-muted/70 text-muted-foreground group-hover:bg-primary/10 group-hover:text-primary flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors">
                                        <Icon className="size-4" />
                                    </div>
                                </div>
                            );

                            return metric.href ? (
                                <Link key={metric.label} href={metric.href} prefetch className="block">
                                    {tile}
                                </Link>
                            ) : (
                                <div key={metric.label}>{tile}</div>
                            );
                        })}
                    </div>
                </section>
            )}
        </div>
    );
}

export default function Overview() {
    const { modules } = usePage<OverviewProps>().props;
    const { groups } = useNavGroups();
    const [refreshing, setRefreshing] = useState(false);

    const visible = modules ? visibleModules(groups, modules) : undefined;
    const alerts = visible ? alertsOf(visible) : undefined;
    const criticalCount = alerts ? alerts.filter((a) => a.metric.tone === 'danger').length : 0;

    const { highlights, highlightKeys } = visible
        ? pickHighlights(visible)
        : { highlights: [], highlightKeys: new Set<string>() };

    // Surface Current Period in the Hero header if present.
    const currentPeriod = visible
        ?.flatMap((m) => m.metrics)
        .find((m) => m.label === 'Current period');

    // Quick-access buttons filtered to pages the user can actually open.
    const allowedHrefs = new Set(
        groups.flatMap((g) => [...g.items.map((i) => hrefOf(i.href)), ...(g.hub ? [hrefOf(g.hub.href)] : [])]),
    );
    const quickLinks = QUICK_LINK_CANDIDATES.filter((c) => allowedHrefs.has(c.href)).slice(0, 3);

    const remainingModules = visible
        ?.map(({ group, metrics }) => ({
            group,
            metrics: metrics.filter((m) => !isAlert(m) && !highlightKeys.has(`${group.title}::${m.label}`)),
        }))
        .filter(({ metrics }) => metrics.length > 0);

    const handleRefresh = () => {
        setRefreshing(true);
        router.reload({
            only: ['modules'],
            onFinish: () => setRefreshing(false),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Overview" />
            <div className="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
                <HeroBanner
                    waiting={alerts?.length}
                    criticalCount={criticalCount}
                    currentPeriod={currentPeriod}
                    quickLinks={quickLinks}
                    refreshing={refreshing}
                    onRefresh={handleRefresh}
                />

                {visible?.length === 0 ? (
                    <Card className="border-border/60 shadow-xs">
                        <CardContent className="flex flex-col items-center justify-center gap-3 py-14 text-center">
                            <div className="bg-muted flex size-12 items-center justify-center rounded-full">
                                <ShieldIcon className="text-muted-foreground size-6" />
                            </div>
                            <div className="space-y-1">
                                <p className="text-sm font-semibold">No modules assigned yet</p>
                                <p className="text-muted-foreground max-w-md text-xs">
                                    There&apos;s nothing to show here for your account yet. Please contact an administrator if you need access to a
                                    module.
                                </p>
                            </div>
                        </CardContent>
                    </Card>
                ) : (
                    <>
                        <FinancialHighlights highlights={highlights} loading={!visible} />
                        <ActionQueue alerts={alerts} />
                        <ModuleBentoGrid modules={remainingModules} />
                    </>
                )}
            </div>
        </AppLayout>
    );
}
