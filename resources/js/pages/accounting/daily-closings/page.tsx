import { useConfirm } from '@/components/confirm-dialog';
import { ListTable, TableCard, TableEmpty } from '@/components/data-table';
import { FilterBar } from '@/components/finance/filter-bar';
import { formatAmount, formatDate, todayIso } from '@/components/finance/format';
import { PageBody, PageHeader } from '@/components/finance/page-header';
import { Paginator, type Paginated } from '@/components/finance/paginator';
import { StatusBadge } from '@/components/finance/status-badge';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { formatPhpCurrency } from '@/lib/currency';
import { hasPermission } from '@/lib/permissions';
import type { Auth, BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { CalendarCheckIcon, CheckCircle2Icon, InfoIcon, LandmarkIcon, PlusIcon, Trash2Icon } from 'lucide-react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Daily Closing & Deposits', href: '/accounting/daily-closings' }];

type CostCenter = { id: number; code: string; name: string };
type BankAccountOption = {
    id: number;
    code: string;
    name: string;
    bank_name: string;
    entity_id: number;
    entity_name: string | null;
    is_other_company: boolean;
};

type UndepositedCheque = {
    id: number;
    receipt_no: string;
    receipt_date: string;
    partner_name: string;
    reference: string | null;
    cheque_bank: string | null;
    cheque_date: string | null;
    amount: number;
};

type DaySummary = {
    cash_collected: number;
    cheque_collected: number;
    pdc_collected: number;
    card_collected: number;
    gcash_collected: number;
    bank_transfer_collected: number;
    total_collected: number;
    receipt_count: number;
    undeposited_cheques: UndepositedCheque[];
};

type ClosingRow = {
    id: number;
    closing_date: string;
    report_no: string;
    cash_collected: string;
    cheque_collected: string;
    pdc_collected: string;
    card_collected: string;
    gcash_collected: string;
    bank_transfer_collected: string;
    cash_counted: string;
    short_over: string;
    status: string;
    prepared_at: string | null;
    approved_at: string | null;
    cost_center?: CostCenter | null;
    prepared_by_user?: { id: number; name: string } | null;
    approved_by_user?: { id: number; name: string } | null;
    deposits?: Array<{
        id: number;
        deposit_slip_no: string;
        source_mode: 'cash' | 'cheque';
        amount: string;
        bank_account?: { id: number; code: string; name: string; bank_name: string; entity?: { id: number; name: string } | null } | null;
    }>;
};

type DepositLine = {
    deposit_slip_no: string;
    source_mode: 'cash' | 'cheque';
    bank_account_id: string;
    amount: string;
};

type Props = {
    closings: Paginated<ClosingRow>;
    filters: Record<string, string | number | null>;
    costCenters: CostCenter[];
    selectedBranchId: number | null;
    selectedDate: string;
    daySummary: DaySummary;
    bankAccounts: BankAccountOption[];
    nextReportNo: string;
    entityName: string | null;
};

export default function DailyClosingsPage({
    closings,
    filters,
    costCenters,
    selectedBranchId,
    selectedDate,
    daySummary,
    bankAccounts,
    nextReportNo,
    entityName,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const canApprove = hasPermission(auth, 'journals.approve') || hasPermission(auth, 'banks.manage');
    const confirm = useConfirm();

    const defaultBankId = bankAccounts[0] ? String(bankAccounts[0].id) : '';
    const form = useForm({
        cost_center_id: selectedBranchId ?? (costCenters[0]?.id ?? ''),
        closing_date: selectedDate || todayIso(),
        report_no: nextReportNo,
        cash_counted: daySummary.cash_collected.toFixed(2),
        notes: '',
        cheque_receipt_ids: daySummary.undeposited_cheques.map((c) => c.id),
        deposits: [
            {
                deposit_slip_no: '',
                source_mode: 'cash' as 'cash' | 'cheque',
                bank_account_id: defaultBankId,
                amount: daySummary.cash_collected > 0 ? daySummary.cash_collected.toFixed(2) : '0.00',
            },
        ] as DepositLine[],
    });

    const { data, setData, errors, processing } = form;

    const refreshSummary = (branchId: number | string, date: string) => {
        router.get(
            '/accounting/daily-closings',
            { cost_center_id: branchId, closing_date: date },
            { preserveState: false, preserveScroll: true },
        );
    };

    const cashCountedNum = Number(data.cash_counted || 0);
    const shortOver = Math.round((cashCountedNum - daySummary.cash_collected) * 100) / 100;

    const updateDeposit = (index: number, patch: Partial<DepositLine>) => {
        setData(
            'deposits',
            data.deposits.map((d, i) => (i === index ? { ...d, ...patch } : d)),
        );
    };

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        const ok = await confirm({
            title: 'Post this Daily Closing?',
            description: `Records Daily Closing ${data.report_no} with ₱${formatAmount(cashCountedNum)} cash counted (${shortOver === 0 ? 'no short/over' : shortOver < 0 ? `₱${formatAmount(Math.abs(shortOver))} shortage` : `₱${formatAmount(shortOver)} overage`}) and posts the bank deposit slips.`,
            confirmLabel: 'Post daily closing',
        });
        if (!ok) return;

        form.transform((d) => ({
            ...d,
            deposits: d.deposits
                .filter((dep) => Number(dep.amount || 0) > 0)
                .map((dep) => ({
                    ...dep,
                    bank_account_id: Number(dep.bank_account_id),
                })),
        }));
        form.post('/accounting/daily-closings', { preserveScroll: true });
    };

    const approveClosing = async (row: ClosingRow) => {
        const ok = await confirm({
            title: `Approve Daily Closing ${row.report_no}?`,
            description: 'Records your approval signature, date and time on this closing.',
            confirmLabel: 'Approve closing',
        });
        if (!ok) return;
        router.post(`/accounting/daily-closings/${row.id}/approve`, {}, { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Daily Closing & Deposits" />
            <PageBody>
                <PageHeader
                    title="Daily Closing & Deposits"
                    description={`Replaces the handwritten Cashier's Report for ${entityName ?? 'this company'}. One numbered closing per branch per day.`}
                />

                <div className="grid gap-5 xl:grid-cols-[460px_1fr]">
                    {/* Section 5.1 Daily Closing Form */}
                    <Card className="self-start">
                        <CardHeader>
                            <CardTitle className="text-base">New Daily Closing</CardTitle>
                            <CardDescription>
                                Collections by mode are totalled by the system from that day's receipts. Enter cash counted and deposit slips.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submit} className="grid gap-4 text-sm">
                                <div className="grid gap-3 sm:grid-cols-3">
                                    <div className="grid min-w-0 gap-1.5">
                                        <Label className="text-xs">Branch *</Label>
                                        <Select
                                            value={String(data.cost_center_id)}
                                            onValueChange={(v) => {
                                                setData('cost_center_id', Number(v));
                                                refreshSummary(v, data.closing_date);
                                            }}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Branch" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {costCenters.map((c) => (
                                                    <SelectItem key={c.id} value={String(c.id)}>
                                                        {c.code} · {c.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <InputError message={errors.cost_center_id} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label className="text-xs">Date *</Label>
                                        <Input
                                            type="date"
                                            value={data.closing_date}
                                            onChange={(e) => {
                                                setData('closing_date', e.target.value);
                                                refreshSummary(data.cost_center_id, e.target.value);
                                            }}
                                        />
                                        <InputError message={errors.closing_date} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label className="text-xs">Report no. *</Label>
                                        <Input
                                            value={data.report_no}
                                            onChange={(e) => setData('report_no', e.target.value)}
                                            className="font-mono"
                                        />
                                        <InputError message={errors.report_no} />
                                    </div>
                                </div>

                                <div className="bg-muted/25 space-y-1.5 rounded-lg border p-3">
                                    <div className="flex items-center justify-between text-xs font-medium">
                                        <span>Collections by mode (System totalled)</span>
                                        <span className="text-muted-foreground">{daySummary.receipt_count} receipt(s)</span>
                                    </div>
                                    <ModeRow label="Cash (Cash on hand)" value={daySummary.cash_collected} />
                                    <ModeRow label="Cheque (Cheques on hand)" value={daySummary.cheque_collected} />
                                    <ModeRow label="Post-dated cheque (PDC on hand)" value={daySummary.pdc_collected} />
                                    <ModeRow label="Card (Card clearing)" value={daySummary.card_collected} />
                                    <ModeRow label="GCash (GCash clearing)" value={daySummary.gcash_collected} />
                                    <ModeRow label="Bank transfer (Already in bank)" value={daySummary.bank_transfer_collected} />
                                    <Separator className="my-1" />
                                    <div className="flex justify-between font-medium">
                                        <span>Total day's collections</span>
                                        <span className="font-mono">₱{formatAmount(daySummary.total_collected)}</span>
                                    </div>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="cash_counted">Cash counted (Typed by cashier) *</Label>
                                        <Input
                                            id="cash_counted"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            value={data.cash_counted}
                                            onChange={(e) => setData('cash_counted', e.target.value)}
                                            className="text-right font-mono"
                                        />
                                        <InputError message={errors.cash_counted} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label className="text-muted-foreground">Short / over (Computed)</Label>
                                        <div
                                            className={`flex h-9 items-center justify-end rounded-md border px-3 font-mono font-semibold ${
                                                shortOver < 0
                                                    ? 'border-red-300 bg-red-50 text-red-700 dark:bg-red-950/30 dark:text-red-400'
                                                    : shortOver > 0
                                                      ? 'border-amber-300 bg-amber-50 text-amber-700 dark:bg-amber-950/30 dark:text-amber-400'
                                                      : 'bg-muted/30'
                                            }`}
                                        >
                                            {shortOver === 0
                                                ? '₱0.00 (Exact)'
                                                : shortOver < 0
                                                  ? `-₱${formatAmount(Math.abs(shortOver))} (Short)`
                                                  : `+₱${formatAmount(shortOver)} (Over)`}
                                        </div>
                                    </div>
                                </div>

                                <Separator />

                                <div className="space-y-2.5">
                                    <div className="flex items-center justify-between">
                                        <Label className="text-xs font-medium">Bank deposits (One line per deposit slip)</Label>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className="h-7 text-xs"
                                            onClick={() =>
                                                setData('deposits', [
                                                    ...data.deposits,
                                                    { deposit_slip_no: '', source_mode: 'cash', bank_account_id: defaultBankId, amount: '0.00' },
                                                ])
                                            }
                                        >
                                            <PlusIcon className="size-3.5" />
                                            Add deposit slip
                                        </Button>
                                    </div>

                                    {data.deposits.map((dep, idx) => {
                                        const chosenBank = bankAccounts.find((b) => String(b.id) === dep.bank_account_id);
                                        return (
                                            <div key={idx} className="bg-muted/20 space-y-2.5 rounded-lg border p-3">
                                                <div className="grid gap-2 sm:grid-cols-2">
                                                    <div className="grid gap-1">
                                                        <Label className="text-xs">Deposit slip no. *</Label>
                                                        <Input
                                                            value={dep.deposit_slip_no}
                                                            onChange={(e) => updateDeposit(idx, { deposit_slip_no: e.target.value })}
                                                            placeholder="Slip #"
                                                            className="font-mono"
                                                        />
                                                    </div>
                                                    <div className="grid min-w-0 gap-1">
                                                        <Label className="text-xs">Source</Label>
                                                        <Select
                                                            value={dep.source_mode}
                                                            onValueChange={(v) => updateDeposit(idx, { source_mode: v as 'cash' | 'cheque' })}
                                                        >
                                                            <SelectTrigger>
                                                                <SelectValue />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="cash">Cash on hand (1000)</SelectItem>
                                                                <SelectItem value="cheque">Cheques on hand (1015)</SelectItem>
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                </div>

                                                <div className="grid gap-2 sm:grid-cols-[1fr_130px_36px]">
                                                    <div className="grid min-w-0 gap-1">
                                                        <Label className="text-xs">Bank account *</Label>
                                                        <Select
                                                            value={dep.bank_account_id}
                                                            onValueChange={(v) => updateDeposit(idx, { bank_account_id: v })}
                                                        >
                                                            <SelectTrigger
                                                                title={
                                                                    chosenBank
                                                                        ? `${chosenBank.code} · ${chosenBank.name} (${chosenBank.bank_name})${chosenBank.is_other_company ? ` [${chosenBank.entity_name}]` : ''}`
                                                                        : undefined
                                                                }
                                                            >
                                                                <SelectValue placeholder="Select bank account" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                {bankAccounts.map((b) => (
                                                                    <SelectItem key={b.id} value={String(b.id)}>
                                                                        {b.code} · {b.name} ({b.bank_name})
                                                                        {b.is_other_company ? ` [${b.entity_name}]` : ''}
                                                                    </SelectItem>
                                                                ))}
                                                            </SelectContent>
                                                        </Select>
                                                    </div>
                                                    <div className="grid gap-1">
                                                        <Label className="text-xs">Amount *</Label>
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            step="0.01"
                                                            value={dep.amount}
                                                            onChange={(e) => updateDeposit(idx, { amount: e.target.value })}
                                                            className="text-right font-mono"
                                                        />
                                                    </div>
                                                    <div className="flex items-end">
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            disabled={data.deposits.length === 1}
                                                            onClick={() =>
                                                                setData(
                                                                    'deposits',
                                                                    data.deposits.filter((_, j) => j !== idx),
                                                                )
                                                            }
                                                        >
                                                            <Trash2Icon className="size-4" />
                                                        </Button>
                                                    </div>
                                                </div>

                                                {chosenBank?.is_other_company && (
                                                    <Alert>
                                                        <InfoIcon className="size-4" />
                                                        <AlertDescription className="text-xs">
                                                            Depositing into <strong>{chosenBank.entity_name}</strong>'s bank account automatically posts a <strong>Due from / Due to Related Entities</strong> balance between the two companies.
                                                        </AlertDescription>
                                                    </Alert>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>

                                <div className="grid gap-1.5">
                                    <Label className="text-xs">Notes</Label>
                                    <Textarea
                                        rows={2}
                                        value={data.notes}
                                        onChange={(e) => setData('notes', e.target.value)}
                                        placeholder="Optional cashier closing notes"
                                    />
                                </div>

                                <Button type="submit" disabled={processing}>
                                    <LandmarkIcon className="size-4" />
                                    {processing ? 'Posting closing…' : 'Post Daily Closing & Deposits'}
                                </Button>
                            </form>
                        </CardContent>
                    </Card>

                    {/* Daily Closing History Table */}
                    <TableCard>
                        <FilterBar
                            url="/accounting/daily-closings"
                            filters={{
                                filter_cost_center_id: filters.cost_center_id ? String(filters.cost_center_id) : null,
                                date_from: filters.date_from,
                                date_to: filters.date_to,
                            }}
                            selects={
                                costCenters.length > 0
                                    ? [
                                          {
                                              key: 'filter_cost_center_id',
                                              label: 'All branches',
                                              options: costCenters.map((c) => ({ value: String(c.id), label: `${c.code} · ${c.name}` })),
                                          },
                                      ]
                                    : []
                            }
                            dateRange={{ from: 'date_from', to: 'date_to' }}
                        />

                        <ListTable
                            rows={closings.data}
                            rowKey={(c) => c.id}
                            sequenceStart={closings.from ?? 1}
                            columns={[
                                {
                                    id: 'report',
                                    header: 'Report & Branch',
                                    cell: (c) => (
                                        <>
                                            <div className="font-mono text-sm font-medium">{c.report_no}</div>
                                            <div className="text-muted-foreground text-xs">
                                                {formatDate(c.closing_date)} · {c.cost_center?.name ?? '—'}
                                            </div>
                                        </>
                                    ),
                                },
                                {
                                    id: 'cash',
                                    header: 'Cash Collected vs Counted',
                                    align: 'right',
                                    className: 'font-mono text-xs tabular-nums',
                                    cell: (c) => (
                                        <>
                                            <div>Collected: {formatAmount(c.cash_collected)}</div>
                                            <div>Counted: {formatAmount(c.cash_counted)}</div>
                                        </>
                                    ),
                                },
                                {
                                    id: 'short_over',
                                    header: 'Short / Over',
                                    align: 'right',
                                    className: 'font-mono tabular-nums',
                                    cell: (c) => {
                                        const diff = Number(c.short_over);
                                        if (diff === 0) return '—';
                                        return (
                                            <span className={diff < 0 ? 'font-medium text-red-600' : 'font-medium text-amber-600'}>
                                                {formatAmount(diff)}
                                            </span>
                                        );
                                    },
                                },
                                {
                                    id: 'deposits',
                                    header: 'Deposits',
                                    cell: (c) => (
                                        <div className="space-y-1 text-xs">
                                            {(c.deposits ?? []).length === 0 ? (
                                                <span className="text-muted-foreground">No bank deposits</span>
                                            ) : (
                                                (c.deposits ?? []).map((d) => (
                                                    <div key={d.id} className="flex items-center gap-1.5">
                                                        <Badge variant="outline" className="font-mono text-[10px]">
                                                            {d.deposit_slip_no}
                                                        </Badge>
                                                        <span>
                                                            {d.bank_account?.code} (₱{formatAmount(d.amount)})
                                                        </span>
                                                    </div>
                                                ))
                                            )}
                                        </div>
                                    ),
                                },
                                {
                                    id: 'signoff',
                                    header: 'Prepared / Approved',
                                    cell: (c) => (
                                        <div className="text-xs">
                                            <div>Prep: {c.prepared_by_user?.name ?? '—'}</div>
                                            <div className="text-muted-foreground">
                                                {c.approved_by_user ? `Appr: ${c.approved_by_user.name}` : 'Awaiting approval'}
                                            </div>
                                        </div>
                                    ),
                                },
                                {
                                    id: 'status',
                                    header: 'Status',
                                    align: 'right',
                                    cell: (c) =>
                                        c.status !== 'approved' && canApprove ? (
                                            <Button size="sm" variant="outline" className="h-7 text-xs" onClick={() => approveClosing(c)}>
                                                <CheckCircle2Icon className="size-3.5" />
                                                Approve
                                            </Button>
                                        ) : (
                                            <StatusBadge status={c.status} />
                                        ),
                                },
                            ]}
                            mobileRow={(c) => (
                                <div className="space-y-1">
                                    <div className="flex items-center justify-between">
                                        <span className="font-mono text-sm font-medium">{c.report_no}</span>
                                        <StatusBadge status={c.status} />
                                    </div>
                                    <div className="text-muted-foreground text-xs">
                                        {formatDate(c.closing_date)} · {c.cost_center?.name ?? '—'} · Counted: {formatPhpCurrency(Number(c.cash_counted))}
                                    </div>
                                </div>
                            )}
                            empty={<TableEmpty icon={CalendarCheckIcon} title="No daily closings recorded yet" description="Use the form on the left to record today's branch closing and bank deposits." />}
                        />
                        <Paginator page={closings} />
                    </TableCard>
                </div>
            </PageBody>
        </AppLayout>
    );
}

function ModeRow({ label, value }: { label: string; value: number }) {
    return (
        <div className="flex justify-between text-xs">
            <span className="text-muted-foreground">{label}</span>
            <span className="font-mono tabular-nums">{formatAmount(value)}</span>
        </div>
    );
}
