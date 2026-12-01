import { useConfirm } from '@/components/confirm-dialog';
import { ListTable, TableCard, TableEmpty } from '@/components/data-table';
import { FilterBar } from '@/components/finance/filter-bar';
import { formatAmount, formatDate, paymentMethodLabels, todayIso } from '@/components/finance/format';
import { PageBody, PageHeader } from '@/components/finance/page-header';
import { Paginator, type Paginated } from '@/components/finance/paginator';
import { StatusBadge } from '@/components/finance/status-badge';
import InputError from '@/components/input-error';
import { StatCard, StatGrid } from '@/components/stat-card';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import AppLayout from '@/layouts/app-layout';
import { formatPhpCurrency } from '@/lib/currency';
import { hasPermission } from '@/lib/permissions';
import type { Auth, BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { ArrowRightCircleIcon, BanknoteIcon, CalendarClockIcon, CheckCircle2Icon, FileCheck2Icon, HandCoinsIcon, InfoIcon, PlusIcon } from 'lucide-react';
import { useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Collections', href: '/billing/collections' }];

type CostCenter = { id: number; code: string; name: string };
type Partner = { id: number; code: string; name: string; type: string; tin?: string | null };
type BankAccount = { id: number; code: string; name: string; bank_name: string };

type OpenReceivable = {
    id: number;
    invoice_id: number;
    invoice_no: string;
    system_invoice_no: string;
    job_slip_no: string | null;
    invoice_date: string;
    cost_center_id: number | null;
    partner_id: number;
    partner_name: string;
    role: 'patient' | 'payer';
    amount_billed: number;
    amount_paid: number;
    balance_due: number;
};

type ReceiptRow = {
    id: number;
    receipt_no: string;
    receipt_date: string;
    payment_method: string;
    amount_received: string;
    tax_withheld: string;
    bir_2307_received: boolean;
    amount_applied: string;
    reference: string | null;
    cheque_bank: string | null;
    cheque_date: string | null;
    cheque_status: string | null;
    status: string;
    partner?: Partner | null;
    cost_center?: CostCenter | null;
    bank_account?: { id: number; code: string; name: string } | null;
    journal_entry?: { id: number; entry_no: string; status: string } | null;
    payments?: Array<{
        id: number;
        amount: string;
        invoice?: { id: number; invoice_no: string; bir_si_or_no: string | null; job_slip_no: string | null } | null;
    }>;
};

type Props = {
    receipts: Paginated<ReceiptRow>;
    filters: Record<string, string | number | boolean | null>;
    costCenters: CostCenter[];
    partners: Partner[];
    openReceivables: OpenReceivable[];
    bankAccounts: BankAccount[];
    paymentMethods: string[];
    nextReceiptNo: string;
    summary: { collectedMtd: number; withheldMtd: number; chequesOnHand: number; pdcCount: number };
};

export default function CollectionsPage({
    receipts,
    filters,
    costCenters,
    partners,
    openReceivables,
    bankAccounts,
    paymentMethods,
    nextReceiptNo,
    summary,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const canCollect = hasPermission(auth, 'billing.collect') || hasPermission(auth, 'billing.manage');
    const [createOpen, setCreateOpen] = useState(false);
    const confirm = useConfirm();

    const maturePdc = async (r: ReceiptRow) => {
        const ok = await confirm({
            title: 'Move Post-Dated Cheque to Cheques on Hand?',
            description: `Cheque #${r.reference} (${r.cheque_bank || 'Bank'}, ₱${formatAmount(r.amount_received)}) will be moved from Post-Dated Cheques on Hand (1016) to Cheques on Hand (1015) so it can be deposited in Daily Closing.`,
            confirmLabel: 'Move to Cheques on Hand',
        });
        if (!ok) return;
        router.post(`/billing/collections/${r.id}/mature-pdc`, {}, { preserveScroll: true });
    };

    const toggle2307 = (r: ReceiptRow) => {
        router.post(`/billing/collections/${r.id}/toggle-2307`, {}, { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Collections" />
            <PageBody>
                <PageHeader
                    title="Collections (Collection Receipts)"
                    description="Every payment is a collection receipt applied to one or more open invoices. Never enter a balance payment as a new sale."
                    actions={
                        canCollect && (
                            <Button onClick={() => setCreateOpen(true)}>
                                <PlusIcon className="size-4" />
                                New collection receipt
                            </Button>
                        )
                    }
                />

                <StatGrid>
                    <StatCard
                        title="Collected this month"
                        value={formatPhpCurrency(summary.collectedMtd)}
                        icon={HandCoinsIcon}
                        tone="success"
                        description="Actual money received"
                    />
                    <StatCard
                        title="Tax withheld (BIR 2307)"
                        value={formatPhpCurrency(summary.withheldMtd)}
                        icon={FileCheck2Icon}
                        tone="info"
                        description="Creditable withholding tax this month"
                    />
                    <StatCard
                        title="Cheques & PDCs on hand"
                        value={formatPhpCurrency(summary.chequesOnHand)}
                        icon={BanknoteIcon}
                        description="Awaiting deposit via Daily Closing"
                    />
                    <StatCard
                        title="Post-dated cheques (PDC)"
                        value={String(summary.pdcCount)}
                        icon={CalendarClockIcon}
                        description="Held until cheque date"
                    />
                </StatGrid>

                <TableCard>
                    <FilterBar
                        url="/billing/collections"
                        filters={{
                            search: filters.search,
                            cost_center_id: filters.cost_center_id ? String(filters.cost_center_id) : null,
                            payment_method: filters.payment_method,
                            cheque_status: filters.cheque_status,
                            date_from: filters.date_from,
                            date_to: filters.date_to,
                            with_2307: filters.with_2307,
                        }}
                        searchPlaceholder="Receipt no., cheque/ref no., patient or payer"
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
                                key: 'payment_method',
                                label: 'All modes',
                                options: paymentMethods.map((m) => ({ value: m, label: paymentMethodLabels[m] ?? m })),
                            },
                            {
                                key: 'cheque_status',
                                label: 'Cheque status',
                                options: [
                                    { value: 'on_hand', label: 'On hand' },
                                    { value: 'matured', label: 'Matured PDC' },
                                    { value: 'deposited', label: 'Deposited' },
                                ],
                            },
                        ]}
                        dateRange={{ from: 'date_from', to: 'date_to' }}
                        chipLabels={{ with_2307: 'With BIR 2307 tax withheld' }}
                    />

                    <ListTable
                        rows={receipts.data}
                        rowKey={(r) => r.id}
                        sequenceStart={receipts.from ?? 1}
                        columns={[
                            {
                                id: 'receipt',
                                header: 'Receipt',
                                cell: (r) => (
                                    <>
                                        <div className="font-mono text-sm font-medium">{r.receipt_no}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {formatDate(r.receipt_date)}
                                            {r.cost_center ? ` · ${r.cost_center.name}` : ''}
                                        </div>
                                    </>
                                ),
                            },
                            {
                                id: 'from',
                                header: 'Received from',
                                cell: (r) => (
                                    <>
                                        <div className="font-medium">{r.partner?.name ?? '—'}</div>
                                        <div className="text-muted-foreground text-xs">
                                            {(r.payments ?? [])
                                                .map((p) => p.invoice?.bir_si_or_no || p.invoice?.invoice_no)
                                                .filter(Boolean)
                                                .join(', ') || 'Opening cheque'}
                                        </div>
                                    </>
                                ),
                            },
                            {
                                id: 'mode',
                                header: 'Mode & Reference',
                                cell: (r) => (
                                    <>
                                        <div className="flex items-center gap-1.5">
                                            <Badge variant="outline" className="text-xs">
                                                {paymentMethodLabels[r.payment_method] ?? r.payment_method}
                                            </Badge>
                                            {r.cheque_status && (
                                                <Badge variant="secondary" className="text-[10px] capitalize">
                                                    {r.cheque_status.replace('_', ' ')}
                                                </Badge>
                                            )}
                                        </div>
                                        {r.reference && (
                                            <div className="text-muted-foreground mt-0.5 font-mono text-xs">
                                                Ref: {r.reference}
                                                {r.cheque_bank ? ` · ${r.cheque_bank}` : ''}
                                                {r.cheque_date ? ` (${formatDate(r.cheque_date, 'short')})` : ''}
                                            </div>
                                        )}
                                    </>
                                ),
                            },
                            {
                                id: 'received',
                                header: 'Amount Received',
                                align: 'right',
                                className: 'font-mono tabular-nums',
                                cell: (r) => formatAmount(r.amount_received),
                            },
                            {
                                id: 'withheld',
                                header: 'Tax Withheld (2307)',
                                align: 'right',
                                className: 'font-mono tabular-nums',
                                cell: (r) =>
                                    Number(r.tax_withheld) > 0 ? (
                                        <div className="space-y-0.5">
                                            <div>{formatAmount(r.tax_withheld)}</div>
                                            <button
                                                type="button"
                                                onClick={() => toggle2307(r)}
                                                className={`text-[10px] underline ${r.bir_2307_received ? 'text-emerald-600' : 'text-amber-600'}`}
                                            >
                                                {r.bir_2307_received ? '2307 Received ✓' : 'Mark 2307 received'}
                                            </button>
                                        </div>
                                    ) : (
                                        '—'
                                    ),
                            },
                            {
                                id: 'applied',
                                header: 'Total Applied',
                                align: 'right',
                                className: 'font-mono font-medium tabular-nums',
                                cell: (r) => formatAmount(r.amount_applied),
                            },
                            {
                                id: 'actions',
                                header: '',
                                align: 'right',
                                cell: (r) =>
                                    r.payment_method === 'pdc' && r.cheque_status === 'on_hand' && canCollect ? (
                                        <Button size="sm" variant="outline" className="h-7 text-xs" onClick={() => maturePdc(r)}>
                                            <ArrowRightCircleIcon className="size-3.5" />
                                            Move to Cheques on Hand
                                        </Button>
                                    ) : r.journal_entry ? (
                                        <StatusBadge status={r.journal_entry.status} />
                                    ) : null,
                            },
                        ]}
                        mobileRow={(r) => (
                            <div className="space-y-1">
                                <div className="flex items-center justify-between">
                                    <span className="font-mono text-sm font-medium">{r.receipt_no}</span>
                                    <span className="font-mono text-sm font-semibold">₱{formatAmount(r.amount_applied)}</span>
                                </div>
                                <div className="text-sm">{r.partner?.name ?? '—'}</div>
                                <div className="text-muted-foreground text-xs">
                                    {paymentMethodLabels[r.payment_method] ?? r.payment_method} · {formatDate(r.receipt_date)}
                                </div>
                            </div>
                        )}
                        empty={<TableEmpty icon={BanknoteIcon} title="No collection receipts found" description="Record customer or payer collections against open invoices." />}
                    />
                    <Paginator page={receipts} />
                </TableCard>
            </PageBody>

            <CollectionReceiptDialog
                open={createOpen}
                onOpenChange={setCreateOpen}
                costCenters={costCenters}
                partners={partners}
                openReceivables={openReceivables}
                bankAccounts={bankAccounts}
                paymentMethods={paymentMethods}
                nextReceiptNo={nextReceiptNo}
            />
        </AppLayout>
    );
}

function CollectionReceiptDialog({
    open,
    onOpenChange,
    costCenters,
    partners,
    openReceivables,
    bankAccounts,
    paymentMethods,
    nextReceiptNo,
}: {
    open: boolean;
    onOpenChange: (v: boolean) => void;
    costCenters: CostCenter[];
    partners: Partner[];
    openReceivables: OpenReceivable[];
    bankAccounts: BankAccount[];
    paymentMethods: string[];
    nextReceiptNo: string;
}) {
    const defaultBranchId = costCenters[0]?.id ?? '';
    const form = useForm({
        cost_center_id: defaultBranchId as number | '',
        receipt_no: nextReceiptNo,
        receipt_date: todayIso(),
        partner_id: '' as number | '',
        payment_method: 'cash',
        amount_received: '0.00',
        tax_withheld: '0.00',
        bir_2307_received: false,
        reference: '',
        cheque_bank: '',
        cheque_date: todayIso(),
        bank_account_id: '',
        notes: '',
        allocations: [] as Array<{ invoice_id: number; invoice_receivable_id: number; amount_applied: string }>,
    });

    const { data, setData, errors, processing } = form;
    const confirm = useConfirm();

    const customerReceivables = useMemo(
        () => (data.partner_id === '' ? [] : openReceivables.filter((r) => r.partner_id === Number(data.partner_id))),
        [openReceivables, data.partner_id],
    );

    const choosePartner = (partnerId: number | '') => {
        const list = partnerId === '' ? [] : openReceivables.filter((r) => r.partner_id === Number(partnerId));
        const defaultAllocs = list.map((r) => ({
            invoice_id: r.invoice_id,
            invoice_receivable_id: r.id,
            amount_applied: r.balance_due.toFixed(2),
        }));
        const total = list.reduce((s, r) => s + r.balance_due, 0);

        setData((prev) => ({
            ...prev,
            partner_id: partnerId,
            allocations: defaultAllocs,
            amount_received: total.toFixed(2),
            tax_withheld: '0.00',
        }));
    };

    const updateAllocation = (recId: number, invoiceId: number, value: string) => {
        const nextAllocs = [...data.allocations];
        const idx = nextAllocs.findIndex((a) => a.invoice_receivable_id === recId);
        if (idx >= 0) {
            nextAllocs[idx] = { ...nextAllocs[idx], amount_applied: value };
        } else {
            nextAllocs.push({ invoice_id: invoiceId, invoice_receivable_id: recId, amount_applied: value });
        }
        const sumApplied = nextAllocs.reduce((s, a) => s + Number(a.amount_applied || 0), 0);
        const withheld = Number(data.tax_withheld || 0);
        setData((prev) => ({
            ...prev,
            allocations: nextAllocs,
            amount_received: Math.max(0, sumApplied - withheld).toFixed(2),
        }));
    };

    const totalApplied = useMemo(
        () => data.allocations.reduce((s, a) => s + Number(a.amount_applied || 0), 0),
        [data.allocations],
    );
    const receivedPlusWithheld = Number(data.amount_received || 0) + Number(data.tax_withheld || 0);
    const matchesApplied = Math.abs(receivedPlusWithheld - totalApplied) < 0.01 && totalApplied > 0;
    const isCheque = ['cheque', 'pdc'].includes(data.payment_method);
    const needsBank = data.payment_method === 'bank_transfer';

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!matchesApplied) return;
        const ok = await confirm({
            title: 'Post this collection receipt?',
            description: `Records ₱${formatAmount(data.amount_received)} received${Number(data.tax_withheld) > 0 ? ` + ₱${formatAmount(data.tax_withheld)} tax withheld (2307)` : ''} applied to open invoice(s).`,
            confirmLabel: 'Post receipt',
        });
        if (!ok) return;

        form.transform((d) => ({
            ...d,
            cost_center_id: d.cost_center_id === '' ? null : Number(d.cost_center_id),
            bank_account_id: needsBank && d.bank_account_id ? Number(d.bank_account_id) : null,
            allocations: d.allocations.filter((a) => Number(a.amount_applied) > 0),
        }));

        form.post('/billing/collections', {
            preserveScroll: true,
            onSuccess: () => {
                onOpenChange(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>New Collection Receipt</DialogTitle>
                        <DialogDescription>
                            Apply a payment received from a patient or payer (e.g. PhilHealth YAKAP, charge account) against one or more open invoices.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 sm:grid-cols-3">
                        <div className="grid gap-1.5">
                            <Label>Branch *</Label>
                            <Select
                                value={data.cost_center_id ? String(data.cost_center_id) : ''}
                                onValueChange={(v) => setData('cost_center_id', Number(v))}
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Select branch" />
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
                            <Label htmlFor="receipt_date">Receipt date *</Label>
                            <Input
                                id="receipt_date"
                                type="date"
                                value={data.receipt_date}
                                onChange={(e) => setData('receipt_date', e.target.value)}
                            />
                            <InputError message={errors.receipt_date} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="receipt_no">Receipt no. *</Label>
                            <Input
                                id="receipt_no"
                                value={data.receipt_no}
                                onChange={(e) => setData('receipt_no', e.target.value)}
                                className="font-mono"
                            />
                            <InputError message={errors.receipt_no} />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label>Received from (Patient or Payer) *</Label>
                        <Combobox
                            options={partners.map((p) => ({ id: p.id, name: `${p.name} · ${p.code}` }))}
                            value={data.partner_id}
                            onValueChange={choosePartner}
                            placeholder="Select patient or payer…"
                        />
                        <InputError message={errors.partner_id} />
                    </div>

                    {data.partner_id !== '' && (
                        <div className="space-y-2 rounded-lg border p-3">
                            <div className="flex items-center justify-between">
                                <Label className="text-xs font-medium">Open invoices of this customer / payer</Label>
                                <span className="text-muted-foreground text-xs">Partial payment allowed</span>
                            </div>
                            {customerReceivables.length === 0 ? (
                                <p className="text-muted-foreground py-2 text-xs">No open invoices found for this customer/payer.</p>
                            ) : (
                                <div className="space-y-2">
                                    {customerReceivables.map((rec) => {
                                        const alloc = data.allocations.find((a) => a.invoice_receivable_id === rec.id);
                                        return (
                                            <div key={rec.id} className="bg-muted/20 flex flex-wrap items-center justify-between gap-2 rounded border p-2 text-xs">
                                                <div>
                                                    <span className="font-mono font-semibold">{rec.invoice_no}</span>
                                                    {rec.job_slip_no && <span className="text-muted-foreground"> · Slip {rec.job_slip_no}</span>}
                                                    <span className="text-muted-foreground block">
                                                        {formatDate(rec.invoice_date)} · Open balance: ₱{formatAmount(rec.balance_due)}
                                                    </span>
                                                </div>
                                                <div className="flex items-center gap-2">
                                                    <Label className="text-xs">Apply ₱</Label>
                                                    <Input
                                                        type="number"
                                                        min="0"
                                                        max={rec.balance_due}
                                                        step="0.01"
                                                        value={alloc?.amount_applied ?? '0.00'}
                                                        onChange={(e) => updateAllocation(rec.id, rec.invoice_id, e.target.value)}
                                                        className="h-8 w-32 text-right font-mono"
                                                    />
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                            <InputError message={errors.allocations} />
                        </div>
                    )}

                    <div className="grid gap-1.5">
                        <Label>Mode *</Label>
                        <ToggleGroup
                            type="single"
                            variant="outline"
                            value={data.payment_method}
                            onValueChange={(v) => v && setData('payment_method', v)}
                            className="flex flex-wrap"
                        >
                            {paymentMethods.map((m) => (
                                <ToggleGroupItem key={m} value={m} className="flex-1 text-xs">
                                    {paymentMethodLabels[m] ?? m}
                                </ToggleGroupItem>
                            ))}
                        </ToggleGroup>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="amount_received">Amount received (Actual money) *</Label>
                            <Input
                                id="amount_received"
                                type="number"
                                min="0"
                                step="0.01"
                                value={data.amount_received}
                                onChange={(e) => setData('amount_received', e.target.value)}
                                className="text-right font-mono"
                            />
                            <InputError message={errors.amount_received} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="tax_withheld">Tax withheld (BIR 2307)</Label>
                            <Input
                                id="tax_withheld"
                                type="number"
                                min="0"
                                step="0.01"
                                value={data.tax_withheld}
                                onChange={(e) => {
                                    const withheld = Number(e.target.value || 0);
                                    setData((prev) => ({
                                        ...prev,
                                        tax_withheld: e.target.value,
                                        amount_received: Math.max(0, totalApplied - withheld).toFixed(2),
                                    }));
                                }}
                                className="text-right font-mono"
                            />
                            <InputError message={errors.tax_withheld} />
                        </div>
                    </div>

                    {Number(data.tax_withheld) > 0 && (
                        <label className="flex items-center justify-between rounded-md border p-2.5 text-xs">
                            <span>BIR Form 2307 certificate received</span>
                            <Switch checked={data.bir_2307_received} onCheckedChange={(v) => setData('bir_2307_received', v)} />
                        </label>
                    )}

                    {data.payment_method !== 'cash' && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="reference">
                                {isCheque ? 'Cheque no. *' : 'Card / GCash / Transfer reference no. *'}
                            </Label>
                            <Input
                                id="reference"
                                value={data.reference}
                                onChange={(e) => setData('reference', e.target.value)}
                                className="font-mono"
                            />
                            <InputError message={errors.reference} />
                        </div>
                    )}

                    {isCheque && (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="cheque_bank">Bank</Label>
                                <Input
                                    id="cheque_bank"
                                    value={data.cheque_bank}
                                    onChange={(e) => setData('cheque_bank', e.target.value)}
                                    placeholder="e.g. Landbank, BDO, BPI"
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="cheque_date">Cheque date</Label>
                                <Input
                                    id="cheque_date"
                                    type="date"
                                    value={data.cheque_date}
                                    onChange={(e) => setData('cheque_date', e.target.value)}
                                />
                            </div>
                        </div>
                    )}

                    {needsBank && (
                        <div className="grid gap-1.5">
                            <Label>Bank account *</Label>
                            <Select value={data.bank_account_id} onValueChange={(v) => setData('bank_account_id', v)}>
                                <SelectTrigger>
                                    <SelectValue placeholder="Select bank account" />
                                </SelectTrigger>
                                <SelectContent>
                                    {bankAccounts.map((b) => (
                                        <SelectItem key={b.id} value={String(b.id)}>
                                            {b.code} · {b.name} ({b.bank_name})
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.bank_account_id} />
                        </div>
                    )}

                    {!matchesApplied && totalApplied > 0 && (
                        <Alert variant="destructive">
                            <InfoIcon className="size-4" />
                            <AlertDescription className="text-xs">
                                Amount received (₱{formatAmount(data.amount_received)}) + Tax withheld (₱{formatAmount(data.tax_withheld)}) must equal Amount applied (₱{formatAmount(totalApplied)}).
                            </AlertDescription>
                        </Alert>
                    )}

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={processing || !matchesApplied}>
                            {processing ? 'Saving…' : 'Record collection receipt'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
