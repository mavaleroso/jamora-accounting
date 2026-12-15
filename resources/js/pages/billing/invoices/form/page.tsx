import { useConfirm } from '@/components/confirm-dialog';
import { formatAmount, paymentMethodLabels, todayIso } from '@/components/finance/format';
import { PageBody, PageHeader } from '@/components/finance/page-header';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { TableShell } from '@/components/ui/table-shell';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { AlertTriangleIcon, ClipboardCheckIcon, InfoIcon, LockIcon, PlusIcon, SearchIcon, Trash2Icon } from 'lucide-react';
import { useMemo, useState } from 'react';

type Partner = { id: number; code: string; name: string; type: string };
type CostCenter = { id: number; code: string; name: string };
type BankAccount = { id: number; code: string; name: string; bank_name: string };
type Item = {
    id: number | string;
    sku: string;
    name: string;
    line_type?: string;
    category: string | null;
    selling_price: string;
    wholesale_price: string | null;
    unit_cost?: string;
    qty_on_hand: string | number;
};

const LINE_TYPES = [
    { value: 'product', label: 'Product' },
    { value: 'eye_exam', label: 'Professional fee / Eye exam' },
    { value: 'service', label: 'Service' },
    { value: 'edging', label: 'Edging' },
    { value: 'repair', label: 'Repair' },
] as const;

const DISCOUNT_TYPES = [
    { value: 'none', label: 'None (VAT inside price)' },
    { value: 'regular', label: 'Regular (% or ₱ off)' },
    { value: 'senior_pwd', label: 'Senior / PWD (VAT-exempt + 20% off)' },
    { value: 'no_charge', label: 'No charge (100% off)' },
] as const;

type DiscountType = 'none' | 'regular' | 'senior_pwd' | 'no_charge';

type Line = {
    line_type: string;
    inventory_item_id: number | string | '';
    optical_item_ref?: string | null;
    description: string;
    quantity: string;
    unit_price: string;
    discount_type: DiscountType;
    discount_mode: 'rate' | 'amount';
    discount_rate: string;
    discount_amount: string;
    discount_reason: string;
    unit_cost: string;
    notes: string;
};

type OpticalCustomer = {
    code: string;
    name: string;
    type: string;
    external_id: string;
};

type PrefillOrder = {
    id: number;
    ts_no: string;
    branch: string;
    customer_name: string;
    is_wholesale_order: boolean;
    payable_total: string;
    amount_paid: string;
    payment_status: string;
    payment_method?: string;
    category: string | null;
    is_senior_pwd: boolean;
    partner_id: number | null;
    partner_name: string | null;
    optical_customer?: OpticalCustomer | null;
    cost_center_id: number | null;
    invoice_date: string;
    notes: string;
    lines: Line[];
};

type PayerShare = {
    partner_id: number | '';
    amount: string;
};

type Props = {
    partners: Partner[];
    costCenters: CostCenter[];
    items: Item[];
    bankAccounts: BankAccount[];
    paymentMethods: string[];
    vatRate: number;
    seniorDiscountRate: number;
    regularDiscountApprovalThresholdPct: number;
    canApproveDiscounts?: boolean;
    nextInvoiceNo: string;
    prefillOrder?: PrefillOrder | null;
};

const blankLine = (): Line => ({
    line_type: 'product',
    inventory_item_id: '',
    optical_item_ref: null,
    description: '',
    quantity: '1',
    unit_price: '0.00',
    discount_type: 'none',
    discount_mode: 'rate',
    discount_rate: '',
    discount_amount: '0.00',
    discount_reason: '',
    unit_cost: '0.00',
    notes: '',
});

const round2 = (n: number) => Math.round(n * 100) / 100;

/**
 * Compute a single line per Section 3.3 & 3.5 of the PDF.
 */
function computeLineValues(line: Line, vatRate: number, seniorRate: number) {
    const qty = Number(line.quantity || 0);
    const tagPrice = Number(line.unit_price || 0);
    const grossInclusive = round2(qty * tagPrice);

    if (line.discount_type === 'no_charge') {
        return {
            vatCode: 'VAT-exempt' as const,
            grossSales: 0,
            rawDiscount: grossInclusive,
            netDiscount: 0,
            netSales: 0,
            vatAmount: 0,
            lineTotal: 0,
            effectivePct: 100,
        };
    }

    if (line.discount_type === 'senior_pwd') {
        const vatExemptSales = round2(grossInclusive / (1 + vatRate));
        const seniorDiscount = round2(vatExemptSales * seniorRate);
        const lineTotal = round2(vatExemptSales - seniorDiscount);
        return {
            vatCode: 'VAT-exempt' as const,
            grossSales: vatExemptSales,
            rawDiscount: round2(grossInclusive - lineTotal),
            netDiscount: seniorDiscount,
            netSales: lineTotal,
            vatAmount: 0,
            lineTotal,
            effectivePct: 20,
        };
    }

    if (line.discount_type === 'regular') {
        const rawDiscount =
            line.discount_mode === 'rate' && Number(line.discount_rate) > 0
                ? round2(grossInclusive * (Number(line.discount_rate) / 100))
                : Math.min(grossInclusive, Math.max(0, round2(Number(line.discount_amount || 0))));
        const reduced = round2(Math.max(0, grossInclusive - rawDiscount));
        const grossSales = round2(grossInclusive / (1 + vatRate));
        const netSales = round2(reduced / (1 + vatRate));
        const vatAmount = round2(reduced - netSales);
        const netDiscount = round2(grossSales - netSales);
        const effectivePct = grossInclusive > 0 ? round2((rawDiscount / grossInclusive) * 100) : 0;

        return {
            vatCode: 'VATable' as const,
            grossSales,
            rawDiscount,
            netDiscount,
            netSales,
            vatAmount,
            lineTotal: reduced,
            effectivePct,
        };
    }

    // None
    const netSales = round2(grossInclusive / (1 + vatRate));
    const vatAmount = round2(grossInclusive - netSales);
    return {
        vatCode: 'VATable' as const,
        grossSales: netSales,
        rawDiscount: 0,
        netDiscount: 0,
        netSales,
        vatAmount,
        lineTotal: grossInclusive,
        effectivePct: 0,
    };
}

export default function InvoiceFormPage({
    partners,
    costCenters = [],
    items,
    bankAccounts = [],
    paymentMethods = ['cash', 'cheque', 'pdc', 'card', 'gcash', 'bank_transfer'],
    vatRate,
    seniorDiscountRate,
    regularDiscountApprovalThresholdPct = 10,
    canApproveDiscounts = false,
    nextInvoiceNo,
    prefillOrder = null,
}: Props) {
    const defaultBranchId = prefillOrder?.cost_center_id ?? costCenters[0]?.id ?? '';
    const initialDate = prefillOrder?.invoice_date || todayIso();
    const initialPaidToday =
        prefillOrder && Number(prefillOrder.amount_paid || 0) > 0 ? Number(prefillOrder.amount_paid).toFixed(2) : '0.00';
    const initialLines: Line[] =
        prefillOrder && prefillOrder.lines.length > 0 ? prefillOrder.lines : [blankLine()];

    const [linkedOrder, setLinkedOrder] = useState<PrefillOrder | null>(prefillOrder);
    const [extraPartners, setExtraPartners] = useState<Partner[]>([]);
    const allPartners = useMemo(() => {
        const ids = new Set(partners.map((p) => p.id));
        return [...partners, ...extraPartners.filter((p) => !ids.has(p.id))];
    }, [partners, extraPartners]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Sales Invoices', href: '/billing/invoices' },
        {
            title: linkedOrder ? `Issue SI · ${linkedOrder.ts_no || `Order #${linkedOrder.id}`}` : 'Issue Sales Invoice',
            href: '/billing/invoices?tab=queue',
        },
    ];

    const form = useForm({
        optical_order_id: prefillOrder?.id ?? (null as number | null),
        cost_center_id: defaultBranchId as number | '',
        partner_id: (prefillOrder?.partner_id ?? '') as number | '',
        optical_customer: (prefillOrder?.optical_customer ?? null) as OpticalCustomer | null,
        invoice_no: nextInvoiceNo,
        bir_si_or_no: nextInvoiceNo,
        job_slip_no: prefillOrder?.ts_no ?? '',
        invoice_date: initialDate,
        due_date: initialDate,
        pricing_type: (prefillOrder?.is_wholesale_order ? 'wholesale' : 'retail') as 'retail' | 'wholesale',
        senior_pwd_name: '',
        senior_pwd_id_no: '',
        notes: prefillOrder?.notes ?? '',
        patient_share: '' as string,
        payers: [] as PayerShare[],
        post_immediately: true,
        amount_paid_today: initialPaidToday,
        payment_payer_id_today: '' as string,
        payment_method_today: prefillOrder?.payment_method || 'cash',
        payment_reference_today: '',
        cheque_bank_today: '',
        cheque_date_today: initialDate,
        bank_account_id_today: '',
        lines: initialLines,
    });

    const { data, setData, errors, processing } = form;
    const [patientShareManual, setPatientShareManual] = useState(false);
    const [lookingUpSlip, setLookingUpSlip] = useState(false);
    const [slipMessage, setSlipMessage] = useState<string | null>(null);

    const lookupJobSlip = async () => {
        const slip = data.job_slip_no.trim();
        if (!slip) return;
        setLookingUpSlip(true);
        setSlipMessage(null);
        try {
            const res = await fetch(`/billing/invoices/lookup-slip?job_slip_no=${encodeURIComponent(slip)}`, {
                headers: { Accept: 'application/json' },
            });
            const json = await res.json();
            if (json.error) {
                setSlipMessage(String(json.error));
                return;
            }
            if (!json.order) {
                setSlipMessage('No job slip found in the optical database with that number.');
                return;
            }
            const prefill = json.prefill as PrefillOrder | undefined;
            if (prefill) {
                setLinkedOrder(prefill);
                if (prefill.partner_id && prefill.partner_name && !allPartners.some((p) => p.id === prefill.partner_id)) {
                    setExtraPartners((prev) => [
                        ...prev,
                        { id: prefill.partner_id!, code: 'POS', name: prefill.partner_name!, type: prefill.is_wholesale_order ? 'wholesale' : 'patient' },
                    ]);
                }
                setData((prev) => ({
                    ...prev,
                    optical_order_id: prefill.id,
                    cost_center_id: prefill.cost_center_id ?? prev.cost_center_id,
                    partner_id: prefill.partner_id ?? '',
                    optical_customer: prefill.optical_customer ?? null,
                    pricing_type: prefill.is_wholesale_order ? 'wholesale' : 'retail',
                    invoice_date: prefill.invoice_date || prev.invoice_date,
                    due_date: prefill.invoice_date || prev.due_date,
                    amount_paid_today: Number(prefill.amount_paid || 0) > 0 ? Number(prefill.amount_paid).toFixed(2) : '0.00',
                    payment_method_today: prefill.payment_method || prev.payment_method_today,
                    notes: prefill.notes || prev.notes,
                    lines: prefill.lines.length > 0 ? prefill.lines : prev.lines,
                }));
                setSlipMessage(`Loaded ${prefill.lines.length} item(s) from Job Slip ${prefill.ts_no} (${prefill.customer_name}).`);
                return;
            }
            const order = json.order;
            const matchedPartner = partners.find(
                (p) => order.customer_name && p.name.toLowerCase() === String(order.customer_name).toLowerCase(),
            );
            const matchedLines: Line[] = Array.isArray(order.items) && order.items.length > 0
                ? order.items.map((it: Record<string, unknown>) => ({
                      ...blankLine(),
                      line_type: it.is_service ? 'service' : 'product',
                      description: String(it.product_label || 'Item'),
                      quantity: String(it.quantity || 1),
                      unit_price: Number(it.gross_amount || it.amount || 0).toFixed(2),
                      unit_cost: Number(it.unit_cost || 0).toFixed(2),
                  }))
                : data.lines;

            setData((prev) => ({
                ...prev,
                optical_order_id: Number(order.id) || prev.optical_order_id,
                partner_id: matchedPartner ? matchedPartner.id : prev.partner_id,
                lines: matchedLines,
            }));
            setSlipMessage(`Loaded ${matchedLines.length} item(s) from Job Slip ${order.ts_no}${order.customer_name ? ` (${order.customer_name})` : ''}.`);
        } catch {
            setSlipMessage('Could not read the optical database.');
        } finally {
            setLookingUpSlip(false);
        }
    };

    const computedLines = useMemo(
        () => data.lines.map((l) => computeLineValues(l, vatRate, seniorDiscountRate)),
        [data.lines, vatRate, seniorDiscountRate],
    );

    const totals = useMemo(() => {
        let grossSales = 0;
        let vatableSales = 0;
        let vatExemptSales = 0;
        let regularDiscount = 0;
        let seniorDiscount = 0;
        let vatAmount = 0;
        let totalDue = 0;
        let hasSeniorPwd = false;
        let needsOwnerApproval = false;

        data.lines.forEach((l, idx) => {
            const c = computedLines[idx];
            grossSales += c.grossSales;
            if (c.vatCode === 'VATable') {
                vatableSales += c.netSales;
            } else {
                vatExemptSales += c.grossSales;
            }
            if (l.discount_type === 'senior_pwd') {
                hasSeniorPwd = true;
                seniorDiscount += c.netDiscount;
            } else if (l.discount_type === 'regular') {
                regularDiscount += c.netDiscount;
                if (c.effectivePct > regularDiscountApprovalThresholdPct) {
                    needsOwnerApproval = true;
                }
            }
            vatAmount += c.vatAmount;
            totalDue += c.lineTotal;
        });

        return {
            grossSales: round2(grossSales),
            vatableSales: round2(vatableSales),
            vatExemptSales: round2(vatExemptSales),
            regularDiscount: round2(regularDiscount),
            seniorDiscount: round2(seniorDiscount),
            totalDiscounts: round2(regularDiscount + seniorDiscount),
            vatAmount: round2(vatAmount),
            totalDue: round2(totalDue),
            hasSeniorPwd,
            needsOwnerApproval,
        };
    }, [data.lines, computedLines, regularDiscountApprovalThresholdPct]);

    const payerTotal = useMemo(
        () => round2(data.payers.reduce((s, p) => s + Number(p.amount || 0), 0)),
        [data.payers],
    );

    const effectivePatientShare = useMemo(() => {
        if (patientShareManual && data.patient_share !== '') {
            return round2(Number(data.patient_share || 0));
        }
        return round2(Math.max(0, totals.totalDue - payerTotal));
    }, [patientShareManual, data.patient_share, totals.totalDue, payerTotal]);

    const shareDifference = useMemo(
        () => round2(effectivePatientShare + payerTotal - totals.totalDue),
        [effectivePatientShare, payerTotal, totals.totalDue],
    );

    const sharesMatch = Math.abs(shareDifference) < 0.01;
    const paidToday = round2(Number(data.amount_paid_today || 0));
    const remainingBalance = round2(Math.max(0, totals.totalDue - paidToday));

    const confirm = useConfirm();
    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!sharesMatch) return;

        const ok = await confirm({
            title: data.post_immediately ? 'Post this sales invoice?' : 'Save this sales invoice as draft?',
            description: data.post_immediately
                ? `Posts the ₱${formatAmount(totals.totalDue)} invoice to the General Ledger${paidToday > 0 ? ` and creates a Collection Receipt for ₱${formatAmount(paidToday)} paid today` : ''}.`
                : `Saves the ₱${formatAmount(totals.totalDue)} invoice as a draft.`,
            confirmLabel: data.post_immediately ? 'Post invoice' : 'Save draft',
        });
        if (!ok) return;

        form.transform((d) => ({
            ...d,
            bir_si_or_no: d.invoice_no,
            patient_share: effectivePatientShare,
            lines: d.lines.map((l) => ({
                line_type: l.line_type,
                description: l.description,
                quantity: l.quantity,
                unit_price: l.unit_price,
                discount_type: l.discount_type,
                discount_rate: l.discount_type === 'regular' && l.discount_mode === 'rate' ? l.discount_rate : null,
                discount_amount: l.discount_type === 'regular' && l.discount_mode === 'amount' ? l.discount_amount : 0,
                discount_reason: l.discount_reason,
                unit_cost: l.unit_cost,
                notes: l.notes,
                inventory_item_id: l.inventory_item_id === '' ? null : l.inventory_item_id,
                optical_item_ref:
                    l.optical_item_ref ||
                    (typeof l.inventory_item_id === 'string' && l.inventory_item_id.startsWith('opt:') ? l.inventory_item_id : null),
            })),
        }));
        form.post('/billing/invoices');
    };

    const lineError = (i: number, field: string) => (errors as Record<string, string>)[`lines.${i}.${field}`];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={linkedOrder ? `Issue Sales Invoice · ${linkedOrder.ts_no}` : 'Issue Sales Invoice'} />
            <form onSubmit={submit}>
                <PageBody>
                    <PageHeader
                        title={linkedOrder ? `Issue Sales Invoice — Slip ${linkedOrder.ts_no}` : 'Issue Sales Invoice'}
                        description="Items and decoded costs were pulled from Optical POS. Confirm BIR discounts, split payers, BIR SI no., and release-day payment."
                        actions={
                            <>
                                <Button type="button" variant="outline" asChild>
                                    <Link href="/billing/invoices?tab=queue">Back to queue</Link>
                                </Button>
                                <Button type="submit" disabled={processing || !sharesMatch}>
                                    {processing ? 'Saving…' : data.post_immediately ? 'Post sales invoice' : 'Save draft'}
                                </Button>
                            </>
                        }
                    />

                    {linkedOrder && (
                        <Alert className="border-primary/30 bg-primary/5">
                            <ClipboardCheckIcon className="size-4 text-primary" />
                            <AlertDescription className="flex flex-wrap items-center justify-between gap-2 text-xs">
                                <span>
                                    Linked to <strong>Optical POS Order #{linkedOrder.id}</strong> (Job Slip{' '}
                                    <span className="font-mono font-semibold">{linkedOrder.ts_no}</span> · {linkedOrder.customer_name}
                                    {linkedOrder.branch ? ` · ${linkedOrder.branch}` : ''}). Posting will stamp the BIR SI no. and mark stock sold in Optical POS.
                                    {linkedOrder.is_senior_pwd && ' Senior/PWD discount was pre-selected — enter the OSCA/PWD Name & ID below.'}
                                </span>
                                <Link href="/billing/invoices?tab=queue" className="font-medium text-primary underline underline-offset-2">
                                    Pick another order
                                </Link>
                            </AlertDescription>
                        </Alert>
                    )}

                    <div className="grid gap-5 xl:grid-cols-[1fr_380px]">
                        <div className="flex min-w-0 flex-col gap-5">
                            {/* Section 3.1 Header fields */}
                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">1. Invoice header</CardTitle>
                                    <CardDescription>
                                        Branch, release date, BIR-registered sales invoice number, optional job slip, and patient details.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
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
                                        <Label htmlFor="invoice_date">Invoice date (Release date) *</Label>
                                        <Input
                                            id="invoice_date"
                                            type="date"
                                            value={data.invoice_date}
                                            onChange={(e) => setData((p) => ({ ...p, invoice_date: e.target.value, due_date: e.target.value }))}
                                        />
                                        <InputError message={errors.invoice_date} />
                                    </div>

                                    <div className="grid gap-1.5">
                                        <Label htmlFor="invoice_no">Sales invoice no. (BIR-registered) *</Label>
                                        <Input
                                            id="invoice_no"
                                            value={data.invoice_no}
                                            onChange={(e) => setData('invoice_no', e.target.value)}
                                            placeholder="Unique per company, no gaps"
                                            className="font-mono"
                                        />
                                        <InputError message={errors.invoice_no} />
                                    </div>

                                    <div className="grid gap-1.5">
                                        <Label htmlFor="job_slip_no">Job slip no. (Optical POS) *</Label>
                                        <div className="flex gap-1.5">
                                            <Input
                                                id="job_slip_no"
                                                value={data.job_slip_no}
                                                onChange={(e) => setData('job_slip_no', e.target.value)}
                                                readOnly={!!linkedOrder}
                                                placeholder="Optical POS Job Slip no."
                                                className="font-mono"
                                            />
                                            {!linkedOrder && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="icon"
                                                    title="Look up Job Slip from Optical Database"
                                                    disabled={lookingUpSlip || !data.job_slip_no.trim()}
                                                    onClick={lookupJobSlip}
                                                >
                                                    <SearchIcon className="size-4" />
                                                </Button>
                                            )}
                                        </div>
                                        {slipMessage && <p className="text-muted-foreground text-xs">{slipMessage}</p>}
                                        <InputError message={errors.job_slip_no || errors.optical_order_id} />
                                    </div>

                                    <div className="grid gap-1.5 sm:col-span-2">
                                        <Label className="flex items-center gap-1.5">
                                            <span>Patient / customer</span>
                                            <LockIcon className="text-muted-foreground size-3" />
                                        </Label>
                                        <div className="bg-muted/40 flex min-h-9 items-center justify-between gap-2 rounded-md border px-3 py-1.5 text-sm">
                                            <span className="font-medium">
                                                {allPartners.find((p) => p.id === data.partner_id)?.name ??
                                                    linkedOrder?.partner_name ??
                                                    data.optical_customer?.name ??
                                                    linkedOrder?.customer_name ??
                                                    '—'}
                                            </span>
                                            {data.optical_customer?.code && (
                                                <span className="text-muted-foreground font-mono text-xs">{data.optical_customer.code}</span>
                                            )}
                                        </div>
                                        {data.partner_id === '' && data.optical_customer && (
                                            <p className="text-muted-foreground text-xs">
                                                New POS customer <strong>{data.optical_customer.name}</strong> ({data.optical_customer.code}) will be saved only when this invoice is posted.
                                            </p>
                                        )}
                                        <InputError message={errors.partner_id} />
                                    </div>

                                    {(totals.hasSeniorPwd || data.senior_pwd_id_no || data.senior_pwd_name) && (
                                        <>
                                            <div className="grid gap-1.5 sm:col-span-2">
                                                <Label htmlFor="senior_pwd_name">Senior / PWD name (from ID presented) *</Label>
                                                <Input
                                                    id="senior_pwd_name"
                                                    value={data.senior_pwd_name}
                                                    onChange={(e) => setData('senior_pwd_name', e.target.value)}
                                                    placeholder="Required when Senior / PWD discount is used"
                                                />
                                                <InputError message={errors.senior_pwd_name} />
                                            </div>
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="senior_pwd_id_no">Senior / PWD ID no. *</Label>
                                                <Input
                                                    id="senior_pwd_id_no"
                                                    value={data.senior_pwd_id_no}
                                                    onChange={(e) => setData('senior_pwd_id_no', e.target.value)}
                                                    placeholder="OSCA / PWD ID number"
                                                    className="font-mono"
                                                />
                                                <InputError message={errors.senior_pwd_id_no} />
                                            </div>
                                        </>
                                    )}
                                </CardContent>
                            </Card>

                            {/* Section 3.2 & 3.3 Line fields & Per-line discount computation (read-only from Optical POS) */}
                            <Card>
                                <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
                                    <div className="space-y-1.5">
                                        <CardTitle className="flex items-center gap-2 text-base">
                                            <span>2. Line items & discounts</span>
                                            <Badge variant="secondary" className="gap-1 text-xs font-normal">
                                                <LockIcon className="size-3" />
                                                Read-only
                                            </Badge>
                                        </CardTitle>
                                        <CardDescription>
                                            Read-only from Optical POS. Items, quantities, prices, and discounts cannot be edited here.
                                        </CardDescription>
                                    </div>
                                    <Badge variant="outline" className="capitalize">
                                        {data.pricing_type}
                                    </Badge>
                                </CardHeader>
                                <CardContent className="flex flex-col gap-4">
                                    <InputError message={errors.lines} />
                                    <TableShell>
                                        <Table>
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead>Type</TableHead>
                                                    <TableHead>Item / service</TableHead>
                                                    <TableHead className="text-right">Qty</TableHead>
                                                    <TableHead className="text-right">Tag price</TableHead>
                                                    <TableHead>Discount</TableHead>
                                                    <TableHead>VAT</TableHead>
                                                    <TableHead className="text-right">Line total</TableHead>
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                {data.lines.map((line, i) => {
                                                    const calc = computedLines[i];
                                                    const typeLabel = LINE_TYPES.find((t) => t.value === line.line_type)?.label ?? line.line_type;
                                                    const discountLabel =
                                                        DISCOUNT_TYPES.find((d) => d.value === line.discount_type)?.label ?? line.discount_type;
                                                    return (
                                                        <TableRow key={i}>
                                                            <TableCell className="whitespace-nowrap">
                                                                <Badge variant="outline" className="text-xs">
                                                                    {typeLabel}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="font-medium">{line.description}</TableCell>
                                                            <TableCell className="text-right font-mono tabular-nums">{line.quantity}</TableCell>
                                                            <TableCell className="text-right font-mono tabular-nums">
                                                                ₱{formatAmount(line.unit_price)}
                                                            </TableCell>
                                                            <TableCell className="text-xs">
                                                                <div>{discountLabel}</div>
                                                                {line.discount_type === 'regular' && Number(line.discount_amount || 0) > 0 && (
                                                                    <div className="text-muted-foreground font-mono">
                                                                        -₱{formatAmount(line.discount_amount)}
                                                                    </div>
                                                                )}
                                                                {line.discount_reason && (
                                                                    <div className="text-muted-foreground">{line.discount_reason}</div>
                                                                )}
                                                            </TableCell>
                                                            <TableCell>
                                                                <Badge
                                                                    variant={calc.vatCode === 'VATable' ? 'outline' : 'secondary'}
                                                                    className="text-xs"
                                                                >
                                                                    {calc.vatCode}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="text-right font-mono font-semibold tabular-nums">
                                                                ₱{formatAmount(calc.lineTotal)}
                                                            </TableCell>
                                                        </TableRow>
                                                    );
                                                })}
                                            </TableBody>
                                        </Table>
                                    </TableShell>

                                    {totals.needsOwnerApproval && (
                                        <Alert>
                                            <AlertTriangleIcon className="size-4" />
                                            <AlertDescription className="text-xs">
                                                One or more Regular discounts exceed the {regularDiscountApprovalThresholdPct}% threshold and require owner approval.
                                            </AlertDescription>
                                        </Alert>
                                    )}
                                </CardContent>
                            </Card>

                            {/* Remarks */}
                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">Remarks</CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <Textarea
                                        rows={2}
                                        value={data.notes}
                                        onChange={(e) => setData('notes', e.target.value)}
                                        placeholder="Optional free-text remarks"
                                    />
                                </CardContent>
                            </Card>
                        </div>

                        {/* Section 3.4 Totals and Who Pays */}
                        <div className="flex flex-col gap-5 xl:sticky xl:top-4 xl:self-start">
                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">3. Computed totals</CardTitle>
                                </CardHeader>
                                <CardContent className="flex flex-col gap-2 text-sm">
                                    <SummaryRow label="Gross sales (net of VAT)" value={totals.grossSales} />
                                    {totals.regularDiscount > 0 && (
                                        <SummaryRow label="Less: Sales discounts (ex-VAT)" value={-totals.regularDiscount} />
                                    )}
                                    {totals.seniorDiscount > 0 && (
                                        <SummaryRow label="Less: Senior / PWD 20% discount" value={-totals.seniorDiscount} />
                                    )}
                                    <SummaryRow label="VATable net sales" value={totals.vatableSales} muted />
                                    {totals.vatExemptSales > 0 && (
                                        <SummaryRow label="VAT-exempt sales" value={totals.vatExemptSales} muted />
                                    )}
                                    <SummaryRow label={`Output VAT (${vatRate * 100}%)`} value={totals.vatAmount} muted />
                                    <Separator className="my-1" />
                                    <div className="flex items-baseline justify-between">
                                        <span className="font-medium">Total due</span>
                                        <span className="font-mono text-xl font-semibold tabular-nums">
                                            ₱{formatAmount(totals.totalDue)}
                                        </span>
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">4. Who pays (Receivable split)</CardTitle>
                                    <CardDescription>
                                        Patient share + payer share(s) must equal the total due (e.g. PhilHealth YAKAP, Las Nieves, Capitol).
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="flex flex-col gap-4 text-sm">
                                    <div className="grid gap-1.5">
                                        <div className="flex items-center justify-between">
                                            <Label htmlFor="patient_share">Amount due from patient</Label>
                                            {patientShareManual && (
                                                <button
                                                    type="button"
                                                    className="text-primary text-xs underline"
                                                    onClick={() => {
                                                        setPatientShareManual(false);
                                                        setData('patient_share', '');
                                                    }}
                                                >
                                                    Auto-compute
                                                </button>
                                            )}
                                        </div>
                                        <Input
                                            id="patient_share"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            value={patientShareManual ? data.patient_share : effectivePatientShare.toFixed(2)}
                                            onChange={(e) => {
                                                setPatientShareManual(true);
                                                setData('patient_share', e.target.value);
                                            }}
                                            className="text-right font-mono"
                                        />
                                        <InputError message={errors.patient_share} />
                                    </div>

                                    <div className="space-y-2.5">
                                        <div className="flex items-center justify-between">
                                            <Label className="text-xs">Amount billed to payer(s)</Label>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="h-7 text-xs"
                                                onClick={() => setData('payers', [...data.payers, { partner_id: '', amount: '0.00' }])}
                                            >
                                                <PlusIcon className="size-3.5" />
                                                Add payer
                                            </Button>
                                        </div>

                                        {data.payers.map((payer, pIdx) => (
                                            <div key={pIdx} className="bg-muted/20 space-y-2 rounded-md border p-2.5">
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="text-muted-foreground text-xs font-medium">Payer #{pIdx + 1}</span>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-6"
                                                        onClick={() =>
                                                            setData(
                                                                'payers',
                                                                data.payers.filter((_, j) => j !== pIdx),
                                                            )
                                                        }
                                                    >
                                                        <Trash2Icon className="size-3.5" />
                                                    </Button>
                                                </div>
                                                <Combobox
                                                    options={partners.map((p) => ({ id: p.id, name: `${p.name} · ${p.code}` }))}
                                                    value={payer.partner_id}
                                                    onValueChange={(v) =>
                                                        setData(
                                                            'payers',
                                                            data.payers.map((row, j) => (j === pIdx ? { ...row, partner_id: v } : row)),
                                                        )
                                                    }
                                                    placeholder="Pick payer (e.g. PhilHealth YAKAP, Las Nieves)…"
                                                />
                                                <Input
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    value={payer.amount}
                                                    onChange={(e) =>
                                                        setData(
                                                            'payers',
                                                            data.payers.map((row, j) => (j === pIdx ? { ...row, amount: e.target.value } : row)),
                                                        )
                                                    }
                                                    placeholder="Amount billed to payer"
                                                    className="text-right font-mono"
                                                />
                                            </div>
                                        ))}
                                    </div>

                                    {!sharesMatch && (
                                        <Alert variant="destructive">
                                            <InfoIcon className="size-4" />
                                            <AlertDescription className="text-xs">
                                                Patient share (₱{formatAmount(effectivePatientShare)}) + Payer share (₱{formatAmount(payerTotal)}) must equal Total due (₱{formatAmount(totals.totalDue)}).
                                            </AlertDescription>
                                        </Alert>
                                    )}

                                    <Separator />

                                    <div className="grid gap-1.5">
                                        <div className="flex items-center justify-between">
                                            <Label htmlFor="amount_paid_today">Amount paid today (on release)</Label>
                                            <button
                                                type="button"
                                                className="text-primary text-xs underline"
                                                onClick={() => setData('amount_paid_today', effectivePatientShare.toFixed(2))}
                                            >
                                                Pay patient share (₱{formatAmount(effectivePatientShare)})
                                            </button>
                                        </div>
                                        <Input
                                            id="amount_paid_today"
                                            type="number"
                                            min="0"
                                            max={totals.totalDue}
                                            step="0.01"
                                            value={data.amount_paid_today}
                                            onChange={(e) => setData('amount_paid_today', e.target.value)}
                                            className="text-right font-mono"
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            Creates a Collection Receipt at the same time.
                                        </p>
                                    </div>

                                    {paidToday > 0 && (
                                        <div className="bg-muted/20 space-y-3 rounded-md border p-3">
                                            {data.payers.some((p) => p.partner_id !== '' && Number(p.amount || 0) > 0) && (
                                                <div className="grid gap-1.5">
                                                    <Label className="text-xs">Received from</Label>
                                                    <Select
                                                        value={data.payment_payer_id_today || 'patient'}
                                                        onValueChange={(v) => setData('payment_payer_id_today', v === 'patient' ? '' : v)}
                                                    >
                                                        <SelectTrigger>
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="patient">
                                                                Patient ({allPartners.find((p) => p.id === data.partner_id)?.name ?? data.optical_customer?.name ?? 'Patient'})
                                                            </SelectItem>
                                                            {data.payers
                                                                .filter((p) => p.partner_id !== '' && Number(p.amount || 0) > 0)
                                                                .map((p, idx) => {
                                                                    const partner = partners.find((pt) => pt.id === p.partner_id);
                                                                    return (
                                                                        <SelectItem key={`${p.partner_id}-${idx}`} value={String(p.partner_id)}>
                                                                            Payer: {partner?.name ?? `#${p.partner_id}`} (₱{formatAmount(p.amount)})
                                                                        </SelectItem>
                                                                    );
                                                                })}
                                                        </SelectContent>
                                                    </Select>
                                                </div>
                                            )}
                                            <div className="grid gap-1.5">
                                                <Label className="text-xs">Payment mode</Label>
                                                <Select
                                                    value={data.payment_method_today}
                                                    onValueChange={(v) => setData('payment_method_today', v)}
                                                >
                                                    <SelectTrigger>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {paymentMethods.map((m) => (
                                                            <SelectItem key={m} value={m}>
                                                                {paymentMethodLabels[m] ?? m}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                            {data.payment_method_today !== 'cash' && (
                                                <div className="grid gap-1.5">
                                                    <Label className="text-xs">Reference / Cheque / GCash no. *</Label>
                                                    <Input
                                                        value={data.payment_reference_today}
                                                        onChange={(e) => setData('payment_reference_today', e.target.value)}
                                                        className="font-mono"
                                                    />
                                                </div>
                                            )}
                                            {['cheque', 'pdc'].includes(data.payment_method_today) && (
                                                <div className="grid grid-cols-2 gap-2">
                                                    <div className="grid gap-1">
                                                        <Label className="text-xs">Cheque bank</Label>
                                                        <Input
                                                            value={data.cheque_bank_today}
                                                            onChange={(e) => setData('cheque_bank_today', e.target.value)}
                                                        />
                                                    </div>
                                                    <div className="grid gap-1">
                                                        <Label className="text-xs">Cheque date</Label>
                                                        <Input
                                                            type="date"
                                                            value={data.cheque_date_today}
                                                            onChange={(e) => setData('cheque_date_today', e.target.value)}
                                                        />
                                                    </div>
                                                </div>
                                            )}
                                            {data.payment_method_today === 'bank_transfer' && (
                                                <div className="grid gap-1.5">
                                                    <Label className="text-xs">Bank account *</Label>
                                                    <Select
                                                        value={data.bank_account_id_today}
                                                        onValueChange={(v) => setData('bank_account_id_today', v)}
                                                    >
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
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    <Separator />

                                    <div className="flex items-baseline justify-between">
                                        <span className="font-medium">Balance in Receivables</span>
                                        <span className="font-mono text-lg font-semibold tabular-nums">
                                            ₱{formatAmount(remainingBalance)}
                                        </span>
                                    </div>

                                    <label className="flex items-center justify-between gap-2 pt-1 text-xs">
                                        <span className="text-muted-foreground">
                                            {totals.needsOwnerApproval && !canApproveDiscounts
                                                ? 'Requires owner approval (will save as draft)'
                                                : 'Post invoice immediately on save'}
                                        </span>
                                        <Switch
                                            checked={totals.needsOwnerApproval && !canApproveDiscounts ? false : data.post_immediately}
                                            disabled={totals.needsOwnerApproval && !canApproveDiscounts}
                                            onCheckedChange={(v) => setData('post_immediately', v)}
                                        />
                                    </label>
                                </CardContent>
                            </Card>
                        </div>
                    </div>
                </PageBody>
            </form>
        </AppLayout>
    );
}

function SummaryRow({ label, value, muted = false }: { label: string; value: number; muted?: boolean }) {
    return (
        <div className={muted ? 'text-muted-foreground flex justify-between' : 'flex justify-between'}>
            <span>{label}</span>
            <span className="font-mono tabular-nums">{formatAmount(value)}</span>
        </div>
    );
}
