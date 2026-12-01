import { ListTable, TableCard, TableEmpty } from '@/components/data-table';
import { FilterBar } from '@/components/finance/filter-bar';
import { daysPastDue, formatAmount, formatDate } from '@/components/finance/format';
import { PageBody, PageHeader } from '@/components/finance/page-header';
import { Paginator, type Paginated } from '@/components/finance/paginator';
import { StatusBadge } from '@/components/finance/status-badge';
import { StatCard, StatGrid } from '@/components/stat-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { formatPhpCurrency } from '@/lib/currency';
import { hasPermission } from '@/lib/permissions';
import type { Auth, BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlarmClockIcon,
    ArrowRightIcon,
    BanknoteIcon,
    ClipboardListIcon,
    FileTextIcon,
    HandCoinsIcon,
    ReceiptIcon,
    RefreshCwIcon,
    SearchIcon,
    XIcon,
} from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Sales Invoices', href: '/billing/invoices' }];

type CostCenter = { id: number; code: string; name: string };
type ReceivableShare = {
    id: number;
    role: 'patient' | 'payer';
    amount_billed: string;
    amount_paid: string;
    balance_due: string;
    partner?: { id: number; code: string; name: string } | null;
};

type InvoiceRow = {
    id: number;
    invoice_no: string;
    bir_si_or_no: string | null;
    job_slip_no: string | null;
    invoice_date: string;
    due_date: string | null;
    pricing_type: 'retail' | 'wholesale';
    status: string;
    is_senior_pwd: boolean;
    total_amount: string;
    amount_paid: string;
    balance_due: string;
    cost_center?: CostCenter | null;
    partner?: { id: number; code: string; name: string; type: string } | null;
    receivables?: ReceivableShare[];
};

type OpticalOrderItem = {
    id: number;
    product_label: string | null;
    quantity: number;
    is_service: boolean;
    gross_amount: string;
    amount: string;
};

type OpticalQueueOrder = {
    id: number;
    ts_no: string;
    branch: string | null;
    customer_name: string | null;
    is_wholesale_order: boolean;
    payable_total: string;
    amount_paid: string | null;
    payment_status: string | null;
    category: string | null;
    category_vat_exempt: boolean | null;
    completed_at: string | null;
    delivered_at: string | null;
    created_at: string | null;
    items: OpticalOrderItem[];
};

type Props = {
    invoices: Paginated<InvoiceRow>;
    filters: Record<string, string | number | boolean | null>;
    costCenters?: CostCenter[];
    opticalConnected?: boolean;
    opticalQueue?: OpticalQueueOrder[];
    opticalQueueTotal?: number;
    opticalQueueScopeLabel?: string;
    summary: { outstanding: number; overdue: number; overdueCount: number; draftCount: number; billedMtd: number; collectedMtd: number };
};

/** Days past due for open invoices; 0 when not open or not late. */
function lateDays(inv: InvoiceRow): number {
    return ['confirmed', 'partially_paid'].includes(inv.status) ? daysPastDue(inv.due_date) : 0;
}

export default function InvoicesPage({
    invoices,
    filters,
    costCenters = [],
    opticalConnected = false,
    opticalQueue = [],
    opticalQueueTotal = 0,
    opticalQueueScopeLabel = 'Optical POS orders',
    summary,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const canManage = hasPermission(auth, 'billing.manage');
    const canCollect = hasPermission(auth, 'billing.collect');

    const activeTab = filters.tab === 'queue' ? 'queue' : 'invoices';
    const [queueSearch, setQueueSearch] = useState(String(filters.queue_search ?? ''));

    const switchTab = (tab: 'invoices' | 'queue') => {
        router.get(
            '/billing/invoices',
            tab === 'queue'
                ? { tab: 'queue', ...(queueSearch.trim() ? { queue_search: queueSearch.trim() } : {}) }
                : {},
            { preserveState: true, replace: true },
        );
    };

    const submitQueueSearch = (e: React.FormEvent) => {
        e.preventDefault();
        router.get(
            '/billing/invoices',
            { tab: 'queue', ...(queueSearch.trim() ? { queue_search: queueSearch.trim() } : {}) },
            { preserveState: true, replace: true },
        );
    };

    const clearQueueSearch = () => {
        setQueueSearch('');
        router.get('/billing/invoices', { tab: 'queue' }, { preserveState: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Sales Invoices" />
            <PageBody>
                <PageHeader
                    title="Sales Invoices"
                    description="Issue BIR Sales Invoices from Optical POS orders on release."
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            {canCollect && (
                                <Button variant="outline" asChild>
                                    <Link href="/billing/collections">
                                        <BanknoteIcon className="size-4" />
                                        Receive collection
                                    </Link>
                                </Button>
                            )}
                            {canManage && opticalConnected && (
                                <Button
                                    variant={activeTab === 'queue' ? 'secondary' : 'default'}
                                    onClick={() => switchTab('queue')}
                                >
                                    <ClipboardListIcon className="size-4" />
                                    Ready to bill
                                    {opticalQueueTotal > 0 && (
                                        <Badge
                                            variant={activeTab === 'queue' ? 'default' : 'secondary'}
                                            className="ml-1 h-5 rounded-full px-1.5 font-mono text-[11px]"
                                        >
                                            {opticalQueueTotal}
                                        </Badge>
                                    )}
                                </Button>
                            )}
                        </div>
                    }
                />

                <StatGrid>
                    <StatCard
                        title="Outstanding receivables"
                        value={formatPhpCurrency(summary.outstanding)}
                        icon={ReceiptIcon}
                        description="Unpaid patient & payer shares"
                    />
                    <StatCard
                        title="Overdue"
                        value={formatPhpCurrency(summary.overdue)}
                        icon={AlarmClockIcon}
                        tone={summary.overdueCount > 0 ? 'danger' : 'success'}
                        emphasize={summary.overdueCount > 0}
                        description={`${summary.overdueCount} invoice${summary.overdueCount === 1 ? '' : 's'} past due`}
                        href={summary.overdueCount > 0 ? '/billing/invoices?overdue=1' : undefined}
                    />
                    <StatCard
                        title="Billed this month"
                        value={formatPhpCurrency(summary.billedMtd)}
                        icon={FileTextIcon}
                        tone="info"
                        description={`${summary.draftCount} draft${summary.draftCount === 1 ? '' : 's'} awaiting confirmation`}
                    />
                    <StatCard
                        title="Collected this month"
                        value={formatPhpCurrency(summary.collectedMtd)}
                        icon={HandCoinsIcon}
                        tone="success"
                        description="Cash, cheque, PDC, card, GCash & transfers"
                    />
                </StatGrid>

                {/* Primary view switcher: Issued Sales Invoices vs Ready-to-Bill Optical POS Queue */}
                <div className="flex flex-wrap items-center justify-between gap-2 border-b pb-2">
                    <div className="flex items-center gap-1.5">
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'invoices' ? 'default' : 'ghost'}
                            onClick={() => switchTab('invoices')}
                        >
                            <ReceiptIcon className="size-4" />
                            Issued Sales Invoices
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'queue' ? 'default' : 'ghost'}
                            onClick={() => switchTab('queue')}
                        >
                            <ClipboardListIcon className="size-4" />
                            Ready to Bill (Optical POS)
                            {opticalConnected && (
                                <Badge
                                    variant={activeTab === 'queue' ? 'secondary' : opticalQueueTotal > 0 ? 'default' : 'outline'}
                                    className="ml-1.5 h-5 rounded-full px-1.5 font-mono text-[11px]"
                                >
                                    {opticalQueueTotal}
                                </Badge>
                            )}
                        </Button>
                    </div>
                    {activeTab === 'queue' && opticalConnected && (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => router.reload({ only: ['opticalQueue', 'opticalQueueTotal'] })}
                        >
                            <RefreshCwIcon className="size-3.5" />
                            Refresh from POS
                        </Button>
                    )}
                </div>

                {activeTab === 'queue' ? (
                    <TableCard>
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3">
                            <div className="space-y-0.5">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="text-sm font-medium">Unbilled Optical POS Orders</p>
                                    <Badge variant="outline" className="h-5 px-2 text-[11px] font-normal">
                                        {opticalQueueScopeLabel}
                                    </Badge>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Filtered to the currently selected company. Click <strong>Issue Sales Invoice</strong> to load items and decoded costs, apply BIR discounts or split payers, and stamp the BIR SI no. back to POS.
                                </p>
                            </div>
                            <form onSubmit={submitQueueSearch} className="flex w-full items-center gap-1.5 sm:w-auto">
                                <div className="relative flex-1 sm:w-72">
                                    <SearchIcon className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        value={queueSearch}
                                        onChange={(e) => setQueueSearch(e.target.value)}
                                        placeholder="Search job slip, patient or branch…"
                                        className="h-9 pl-8 pr-8"
                                    />
                                    {queueSearch && (
                                        <button
                                            type="button"
                                            onClick={clearQueueSearch}
                                            className="absolute top-1/2 right-2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                            title="Clear search"
                                        >
                                            <XIcon className="size-3.5" />
                                        </button>
                                    )}
                                </div>
                                <Button type="submit" size="sm" variant="secondary">
                                    Search
                                </Button>
                            </form>
                        </div>

                        <ListTable
                            rows={opticalQueue}
                            rowKey={(o) => o.id}
                            rowAccent={(o) => (o.delivered_at ? 'bg-emerald-500' : 'bg-amber-500')}
                            columns={[
                                {
                                    id: 'slip',
                                    header: 'Job Slip / Order',
                                    cell: (o) => (
                                        <>
                                            <div className="font-mono text-sm font-medium">{o.ts_no || `Order #${o.id}`}</div>
                                            <div className="flex flex-wrap items-center gap-1 pt-0.5 text-xs text-muted-foreground">
                                                <span>POS #{o.id}</span>
                                                {o.branch && <span>· {o.branch}</span>}
                                            </div>
                                        </>
                                    ),
                                },
                                {
                                    id: 'customer',
                                    header: 'Patient / Customer',
                                    cell: (o) => (
                                        <>
                                            <div className="font-medium">{o.customer_name || 'Walk-in'}</div>
                                            <div className="flex flex-wrap gap-1 pt-0.5">
                                                <Badge variant="outline" className="h-5 px-1.5 text-[10px] font-normal">
                                                    {o.is_wholesale_order ? 'Wholesale' : 'Retail'}
                                                </Badge>
                                                {o.category_vat_exempt && (
                                                    <Badge variant="secondary" className="h-5 px-1.5 text-[10px] font-normal">
                                                        Senior/PWD ({o.category})
                                                    </Badge>
                                                )}
                                                {o.delivered_at && (
                                                    <Badge variant="secondary" className="h-5 bg-emerald-500/10 px-1.5 text-[10px] font-normal text-emerald-700 dark:text-emerald-300">
                                                        Released
                                                    </Badge>
                                                )}
                                            </div>
                                        </>
                                    ),
                                },
                                {
                                    id: 'items',
                                    header: 'Items',
                                    minScreen: 'md',
                                    cell: (o) => {
                                        const count = o.items.length;
                                        const preview = o.items
                                            .slice(0, 2)
                                            .map((it) => it.product_label || 'Item')
                                            .join(', ');
                                        return (
                                            <div className="max-w-xs">
                                                <div className="truncate text-sm">{preview || 'No items attached'}</div>
                                                <div className="text-xs text-muted-foreground">
                                                    {count} line{count === 1 ? '' : 's'}
                                                    {count > 2 ? ` (+${count - 2} more)` : ''}
                                                </div>
                                            </div>
                                        );
                                    },
                                },
                                {
                                    id: 'date',
                                    header: 'Order Date',
                                    minScreen: 'lg',
                                    className: 'whitespace-nowrap',
                                    cell: (o) => formatDate(o.delivered_at || o.created_at),
                                },
                                {
                                    id: 'total',
                                    header: 'POS Total',
                                    align: 'right',
                                    className: 'font-mono font-medium tabular-nums',
                                    cell: (o) => formatAmount(o.payable_total),
                                },
                                {
                                    id: 'action',
                                    header: '',
                                    align: 'right',
                                    cell: (o) =>
                                        canManage ? (
                                            <Button size="sm" asChild>
                                                <Link href={`/billing/invoices/create?optical_order_id=${o.id}`}>
                                                    Issue Sales Invoice
                                                    <ArrowRightIcon className="size-3.5" />
                                                </Link>
                                            </Button>
                                        ) : null,
                                },
                            ]}
                            mobileRow={(o) => (
                                <div className="space-y-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="truncate font-mono text-sm font-medium">{o.ts_no || `Order #${o.id}`}</span>
                                        <span className="font-mono text-sm font-medium tabular-nums">₱{formatAmount(o.payable_total)}</span>
                                    </div>
                                    <div className="truncate text-sm">{o.customer_name || 'Walk-in'}</div>
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-xs text-muted-foreground">
                                            {o.branch || 'POS'} · {o.items.length} line{o.items.length === 1 ? '' : 's'}
                                        </span>
                                        {canManage && (
                                            <Button size="sm" asChild>
                                                <Link href={`/billing/invoices/create?optical_order_id=${o.id}`}>
                                                    Issue SI
                                                    <ArrowRightIcon className="size-3.5" />
                                                </Link>
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            )}
                            empty={
                                <TableEmpty
                                    icon={ClipboardListIcon}
                                    title={opticalConnected ? 'All Optical POS orders are billed' : 'Optical POS database not connected'}
                                    description={
                                        opticalConnected
                                            ? 'New orders created in Optical POS will appear here automatically ready for BIR Sales Invoice issuance.'
                                            : 'Configure the Optical POS database connection to pull unbilled orders ready for BIR Sales Invoice issuance.'
                                    }
                                />
                            }
                        />
                        {opticalQueueTotal > opticalQueue.length && (
                            <div className="border-t px-4 py-2.5 text-xs text-muted-foreground">
                                Showing latest {opticalQueue.length} of {opticalQueueTotal} unbilled orders. Use the search bar above to find older job slips.
                            </div>
                        )}
                    </TableCard>
                ) : (
                <TableCard>
                    <FilterBar
                        url="/billing/invoices"
                        filters={{
                            search: filters.search,
                            cost_center_id: filters.cost_center_id ? String(filters.cost_center_id) : null,
                            status: filters.status,
                            pricing_type: filters.pricing_type,
                            date_from: filters.date_from,
                            date_to: filters.date_to,
                            overdue: filters.overdue,
                        }}
                        searchPlaceholder="Sales invoice no., job slip no., patient or payer"
                        selects={[
                            ...(costCenters.length > 0
                                ? [
                                      {
                                          key: 'cost_center_id',
                                          label: 'All branches',
                                          options: costCenters.map((c) => ({ value: String(c.id), label: `${c.code} · ${c.name}` })),
                                      },
                                  ]
                                : []),
                            {
                                key: 'status',
                                label: 'Statuses',
                                options: [
                                    { value: 'draft', label: 'Draft' },
                                    { value: 'confirmed', label: 'Open' },
                                    { value: 'partially_paid', label: 'Partially paid' },
                                    { value: 'paid', label: 'Paid' },
                                ],
                            },
                            {
                                key: 'pricing_type',
                                label: 'Pricing',
                                options: [
                                    { value: 'retail', label: 'Retail' },
                                    { value: 'wholesale', label: 'Wholesale' },
                                ],
                            },
                        ]}
                        dateRange={{ from: 'date_from', to: 'date_to' }}
                        chipLabels={{ overdue: 'Overdue only' }}
                    />
                    <ListTable
                        rows={invoices.data}
                        rowKey={(inv) => inv.id}
                        sequenceStart={invoices.from ?? 1}
                        onRowClick={(inv) => router.visit(`/billing/invoices/${inv.id}`)}
                        rowAccent={(inv) => (lateDays(inv) > 0 ? 'bg-red-500' : 'bg-primary')}
                        columns={[
                            {
                                id: 'invoice',
                                header: 'Sales Invoice',
                                cell: (inv) => (
                                    <>
                                        <div className="font-mono text-sm font-medium">{inv.bir_si_or_no || inv.invoice_no}</div>
                                        <div className="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                                            {inv.cost_center && <span>{inv.cost_center.name}</span>}
                                            {inv.job_slip_no && <span>· Slip {inv.job_slip_no}</span>}
                                        </div>
                                    </>
                                ),
                            },
                            {
                                id: 'customer',
                                header: 'Patient & Payer(s)',
                                cell: (inv) => {
                                    const payers = (inv.receivables ?? []).filter((r) => r.role === 'payer');
                                    return (
                                        <>
                                            <div className="font-medium">{inv.partner?.name ?? '—'}</div>
                                            <div className="flex flex-wrap gap-1 pt-0.5">
                                                <Badge variant="outline" className="h-5 px-1.5 text-[10px] font-normal capitalize">
                                                    {inv.pricing_type}
                                                </Badge>
                                                {inv.is_senior_pwd && (
                                                    <Badge variant="outline" className="h-5 px-1.5 text-[10px] font-normal">
                                                        Senior/PWD
                                                    </Badge>
                                                )}
                                                {payers.map((p) => (
                                                    <Badge key={p.id} variant="secondary" className="h-5 px-1.5 text-[10px] font-normal">
                                                        Payer: {p.partner?.name} (₱{formatAmount(p.amount_billed)})
                                                    </Badge>
                                                ))}
                                            </div>
                                        </>
                                    );
                                },
                            },
                            { id: 'date', header: 'Release Date', minScreen: 'lg', className: 'whitespace-nowrap', cell: (inv) => formatDate(inv.invoice_date) },
                            {
                                id: 'due',
                                header: 'Due',
                                className: 'whitespace-nowrap',
                                cell: (inv) => (
                                    <>
                                        {formatDate(inv.due_date)}
                                        {lateDays(inv) > 0 && <div className="text-xs font-medium text-red-600 dark:text-red-400">{lateDays(inv)} days overdue</div>}
                                    </>
                                ),
                            },
                            { id: 'status', header: 'Status', cell: (inv) => <StatusBadge status={lateDays(inv) > 0 ? 'overdue' : inv.status} /> },
                            { id: 'total', header: 'Total Due', align: 'right', className: 'font-mono tabular-nums', cell: (inv) => formatAmount(inv.total_amount) },
                            { id: 'paid', header: 'Paid', align: 'right', minScreen: 'xl', className: 'font-mono text-muted-foreground tabular-nums', cell: (inv) => formatAmount(inv.amount_paid) },
                            { id: 'balance', header: 'Balance', align: 'right', className: 'font-mono font-medium tabular-nums', cell: (inv) => formatAmount(inv.balance_due) },
                        ]}
                        mobileRow={(inv) => (
                            <div className="space-y-1">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="truncate font-mono text-sm font-medium">{inv.bir_si_or_no || inv.invoice_no}</span>
                                    <span className="font-mono text-sm font-medium tabular-nums">{formatAmount(inv.balance_due)}</span>
                                </div>
                                <div className="truncate text-sm">{inv.partner?.name ?? '—'}</div>
                                <div className="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                                    <StatusBadge status={lateDays(inv) > 0 ? 'overdue' : inv.status} />
                                    <span>{formatDate(inv.invoice_date)}</span>
                                </div>
                            </div>
                        )}
                        empty={<TableEmpty icon={ReceiptIcon} title="No invoices match these filters" description="Try a different search, branch, status or date range." />}
                    />
                    <Paginator page={invoices} />
                </TableCard>
                )}
            </PageBody>
        </AppLayout>
    );
}
