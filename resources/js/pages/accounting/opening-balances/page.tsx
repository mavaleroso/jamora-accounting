import { formatAmount, formatDate } from '@/components/finance/format';
import { PageBody, PageHeader } from '@/components/finance/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/finance/tabs';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { BanknoteIcon, CheckCircle2Icon, LandmarkIcon, PackageIcon, PlusIcon, ReceiptIcon, ScaleIcon } from 'lucide-react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Opening Balances', href: '/accounting/opening-balances' }];

type CostCenter = { id: number; code: string; name: string };
type Partner = { id: number; code: string; name: string; type: string };
type BankAccount = { id: number; code: string; name: string; bank_name: string };
type AccountOption = { id: number; code: string; name: string };

type Props = {
    cutoffDate: string;
    entityName: string | null;
    isProductEntity: boolean;
    productEntityCode: string;
    openingInventoryEntry: {
        id: number;
        entry_no: string;
        entry_date: string;
        status: string;
        total_debit: string;
    } | null;
    costCenters: CostCenter[];
    partners: Partner[];
    bankAccounts: BankAccount[];
    accounts: AccountOption[];
    openingReceivables: Array<{
        id: number;
        invoice_no: string;
        job_slip_no: string | null;
        invoice_date: string;
        total_amount: string;
        balance_due: string;
        partner?: Partner | null;
        cost_center?: CostCenter | null;
    }>;
    openingCheques: Array<{
        id: number;
        receipt_no: string;
        payment_method: string;
        reference: string | null;
        cheque_bank: string | null;
        cheque_date: string | null;
        amount_received: string;
        cheque_status: string | null;
        partner?: Partner | null;
    }>;
    openingEntries: Array<{
        id: number;
        entry_no: string;
        entry_date: string;
        source_type: string;
        reference: string | null;
        memo: string | null;
        total_debit: string;
    }>;
    inventoryStock: {
        on_hand_total?: number;
        on_hand_value_total?: number;
    } | null;
};

export default function OpeningBalancesPage({
    cutoffDate,
    entityName,
    isProductEntity,
    productEntityCode,
    openingInventoryEntry,
    costCenters,
    partners,
    bankAccounts,
    accounts,
    openingReceivables,
    openingCheques,
    openingEntries,
    inventoryStock,
}: Props) {
    const defaultBranchId = costCenters[0]?.id ?? '';
    const inventoryForm = useForm({});

    const receivableForm = useForm({
        cost_center_id: defaultBranchId as number | '',
        partner_id: '' as number | '',
        role: 'patient' as 'patient' | 'payer',
        invoice_no: '',
        job_slip_no: '',
        invoice_date: cutoffDate,
        amount: '',
        notes: '',
    });

    const chequeForm = useForm({
        cost_center_id: defaultBranchId as number | '',
        partner_id: '' as number | '',
        payment_method: 'cheque' as 'cheque' | 'pdc',
        reference: '',
        cheque_bank: '',
        cheque_date: cutoffDate,
        amount: '',
    });

    const clearingForm = useForm({
        cost_center_id: defaultBranchId as number | '',
        clearing_type: 'card' as 'card' | 'gcash',
        batch_date: cutoffDate,
        reference: '',
        amount: '',
    });

    const bankForm = useForm({
        bank_account_id: bankAccounts[0] ? String(bankAccounts[0].id) : '',
        amount: '',
        reference: '',
    });

    const accountForm = useForm({
        account_id: '' as number | '',
        side: 'debit' as 'debit' | 'credit',
        amount: '',
        cost_center_id: defaultBranchId as number | '',
        memo: '',
    });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Opening Balances" />
            <PageBody>
                <PageHeader
                    title="Go-Live Opening Balances"
                    description={`Past transactions are not migrated. Enter ${entityName ?? 'this company'}'s balances as of ${formatDate(cutoffDate)} with item detail where required so they can be cleared in 2027.`}
                />

                <Tabs defaultValue="receivables" className="space-y-4">
                    <TabsList className="flex flex-wrap">
                        <TabsTrigger value="receivables">1. Receivables (Per Unpaid Invoice)</TabsTrigger>
                        <TabsTrigger value="cheques">2. Cheques & PDCs on Hand</TabsTrigger>
                        <TabsTrigger value="clearing">3. Card & GCash Clearing</TabsTrigger>
                        <TabsTrigger value="banks">4. Bank Accounts & Inventory</TabsTrigger>
                        <TabsTrigger value="other">5. All Other Accounts</TabsTrigger>
                    </TabsList>

                    {/* 1. Receivables */}
                    <TabsContent value="receivables" className="grid gap-5 lg:grid-cols-[400px_1fr]">
                        <Card className="self-start">
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <ReceiptIcon className="size-4" />
                                    Add Unpaid Invoice / Slip
                                </CardTitle>
                                <CardDescription>
                                    One line per unpaid invoice or slip as of {formatDate(cutoffDate)}, per customer or payer.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <form
                                    className="grid gap-3 text-sm"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        receivableForm.post('/accounting/opening-balances/receivables', {
                                            preserveScroll: true,
                                            onSuccess: () => receivableForm.reset('invoice_no', 'job_slip_no', 'amount', 'notes'),
                                        });
                                    }}
                                >
                                    <div className="grid gap-1.5">
                                        <Label>Customer or Payer *</Label>
                                        <Combobox
                                            options={partners.map((p) => ({ id: p.id, name: `${p.name} · ${p.code}` }))}
                                            value={receivableForm.data.partner_id}
                                            onValueChange={(v) => receivableForm.setData('partner_id', v)}
                                            placeholder="Select patient or payer…"
                                        />
                                        <InputError message={receivableForm.errors.partner_id} />
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Debtor Role</Label>
                                            <Select
                                                value={receivableForm.data.role}
                                                onValueChange={(v) => receivableForm.setData('role', v as 'patient' | 'payer')}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="patient">Patient</SelectItem>
                                                    <SelectItem value="payer">Payer (PhilHealth / Charge)</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Branch</Label>
                                            <Select
                                                value={String(receivableForm.data.cost_center_id)}
                                                onValueChange={(v) => receivableForm.setData('cost_center_id', Number(v))}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {costCenters.map((c) => (
                                                        <SelectItem key={c.id} value={String(c.id)}>
                                                            {c.code} · {c.name}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Invoice / Slip No. *</Label>
                                            <Input
                                                value={receivableForm.data.invoice_no}
                                                onChange={(e) => receivableForm.setData('invoice_no', e.target.value)}
                                                className="font-mono"
                                            />
                                            <InputError message={receivableForm.errors.invoice_no} />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Job Slip No.</Label>
                                            <Input
                                                value={receivableForm.data.job_slip_no}
                                                onChange={(e) => receivableForm.setData('job_slip_no', e.target.value)}
                                                className="font-mono"
                                            />
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Invoice Date *</Label>
                                            <Input
                                                type="date"
                                                max={cutoffDate}
                                                value={receivableForm.data.invoice_date}
                                                onChange={(e) => receivableForm.setData('invoice_date', e.target.value)}
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Unpaid Balance (₱) *</Label>
                                            <Input
                                                type="number"
                                                min="0.01"
                                                step="0.01"
                                                value={receivableForm.data.amount}
                                                onChange={(e) => receivableForm.setData('amount', e.target.value)}
                                                className="text-right font-mono"
                                            />
                                            <InputError message={receivableForm.errors.amount} />
                                        </div>
                                    </div>
                                    <Button type="submit" disabled={receivableForm.processing}>
                                        <PlusIcon className="size-4" />
                                        Record opening receivable
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Recorded Opening Receivables</CardTitle>
                            </CardHeader>
                            <CardContent>
                                {openingReceivables.length === 0 ? (
                                    <p className="text-muted-foreground text-sm">No opening receivables entered yet.</p>
                                ) : (
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Invoice / Slip</TableHead>
                                                <TableHead>Branch</TableHead>
                                                <TableHead>Customer / Payer</TableHead>
                                                <TableHead>Date</TableHead>
                                                <TableHead className="text-right">Open Balance</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {openingReceivables.map((r) => (
                                                <TableRow key={r.id}>
                                                    <TableCell className="font-mono">{r.invoice_no}</TableCell>
                                                    <TableCell>{r.cost_center?.name ?? '—'}</TableCell>
                                                    <TableCell>{r.partner?.name ?? '—'}</TableCell>
                                                    <TableCell>{formatDate(r.invoice_date)}</TableCell>
                                                    <TableCell className="text-right font-mono">{formatAmount(r.balance_due)}</TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* 2. Cheques & PDCs on Hand */}
                    <TabsContent value="cheques" className="grid gap-5 lg:grid-cols-[400px_1fr]">
                        <Card className="self-start">
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <BanknoteIcon className="size-4" />
                                    Add Cheque or PDC on Hand
                                </CardTitle>
                                <CardDescription>One line per undeposited cheque as of {formatDate(cutoffDate)}.</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <form
                                    className="grid gap-3 text-sm"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        chequeForm.post('/accounting/opening-balances/cheques', {
                                            preserveScroll: true,
                                            onSuccess: () => chequeForm.reset('reference', 'cheque_bank', 'amount'),
                                        });
                                    }}
                                >
                                    <div className="grid gap-1.5">
                                        <Label>Received From *</Label>
                                        <Combobox
                                            options={partners.map((p) => ({ id: p.id, name: `${p.name} · ${p.code}` }))}
                                            value={chequeForm.data.partner_id}
                                            onValueChange={(v) => chequeForm.setData('partner_id', v)}
                                            placeholder="Select customer or payer…"
                                        />
                                        <InputError message={chequeForm.errors.partner_id} />
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Type *</Label>
                                            <Select
                                                value={chequeForm.data.payment_method}
                                                onValueChange={(v) => chequeForm.setData('payment_method', v as 'cheque' | 'pdc')}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="cheque">Cheque on hand (1015)</SelectItem>
                                                    <SelectItem value="pdc">Post-dated cheque (1016)</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Cheque No. *</Label>
                                            <Input
                                                value={chequeForm.data.reference}
                                                onChange={(e) => chequeForm.setData('reference', e.target.value)}
                                                className="font-mono"
                                            />
                                            <InputError message={chequeForm.errors.reference} />
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Bank *</Label>
                                            <Input
                                                value={chequeForm.data.cheque_bank}
                                                onChange={(e) => chequeForm.setData('cheque_bank', e.target.value)}
                                                placeholder="e.g. BDO, BPI"
                                            />
                                            <InputError message={chequeForm.errors.cheque_bank} />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Cheque Date *</Label>
                                            <Input
                                                type="date"
                                                value={chequeForm.data.cheque_date}
                                                onChange={(e) => chequeForm.setData('cheque_date', e.target.value)}
                                            />
                                        </div>
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label>Amount (₱) *</Label>
                                        <Input
                                            type="number"
                                            min="0.01"
                                            step="0.01"
                                            value={chequeForm.data.amount}
                                            onChange={(e) => chequeForm.setData('amount', e.target.value)}
                                            className="text-right font-mono"
                                        />
                                        <InputError message={chequeForm.errors.amount} />
                                    </div>
                                    <Button type="submit" disabled={chequeForm.processing}>
                                        <PlusIcon className="size-4" />
                                        Record opening cheque
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Recorded Opening Cheques & PDCs</CardTitle>
                            </CardHeader>
                            <CardContent>
                                {openingCheques.length === 0 ? (
                                    <p className="text-muted-foreground text-sm">No opening cheques entered yet.</p>
                                ) : (
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Cheque No.</TableHead>
                                                <TableHead>Type</TableHead>
                                                <TableHead>Bank & Date</TableHead>
                                                <TableHead>Customer</TableHead>
                                                <TableHead className="text-right">Amount</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {openingCheques.map((c) => (
                                                <TableRow key={c.id}>
                                                    <TableCell className="font-mono">{c.reference}</TableCell>
                                                    <TableCell>
                                                        <Badge variant="outline">{c.payment_method === 'pdc' ? 'PDC' : 'Cheque'}</Badge>
                                                    </TableCell>
                                                    <TableCell className="text-xs">
                                                        {c.cheque_bank} · {formatDate(c.cheque_date)}
                                                    </TableCell>
                                                    <TableCell>{c.partner?.name ?? '—'}</TableCell>
                                                    <TableCell className="text-right font-mono">{formatAmount(c.amount_received)}</TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* 3. Card & GCash Clearing */}
                    <TabsContent value="clearing" className="grid gap-5 lg:grid-cols-[400px_1fr]">
                        <Card className="self-start">
                            <CardHeader>
                                <CardTitle className="text-base">Add Uncredited Card / GCash Batch</CardTitle>
                                <CardDescription>One line per uncredited batch as of {formatDate(cutoffDate)}.</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <form
                                    className="grid gap-3 text-sm"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        clearingForm.post('/accounting/opening-balances/clearing', {
                                            preserveScroll: true,
                                            onSuccess: () => clearingForm.reset('reference', 'amount'),
                                        });
                                    }}
                                >
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Account *</Label>
                                            <Select
                                                value={clearingForm.data.clearing_type}
                                                onValueChange={(v) => clearingForm.setData('clearing_type', v as 'card' | 'gcash')}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="card">Card clearing (1020)</SelectItem>
                                                    <SelectItem value="gcash">GCash clearing (1030)</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Batch Date *</Label>
                                            <Input
                                                type="date"
                                                max={cutoffDate}
                                                value={clearingForm.data.batch_date}
                                                onChange={(e) => clearingForm.setData('batch_date', e.target.value)}
                                            />
                                        </div>
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label>Batch / Settlement Reference *</Label>
                                        <Input
                                            value={clearingForm.data.reference}
                                            onChange={(e) => clearingForm.setData('reference', e.target.value)}
                                            className="font-mono"
                                        />
                                        <InputError message={clearingForm.errors.reference} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label>Uncredited Batch Amount (₱) *</Label>
                                        <Input
                                            type="number"
                                            min="0.01"
                                            step="0.01"
                                            value={clearingForm.data.amount}
                                            onChange={(e) => clearingForm.setData('amount', e.target.value)}
                                            className="text-right font-mono"
                                        />
                                        <InputError message={clearingForm.errors.amount} />
                                    </div>
                                    <Button type="submit" disabled={clearingForm.processing}>
                                        <PlusIcon className="size-4" />
                                        Record uncredited batch
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Recent Opening Journal Postings</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <OpeningEntriesTable entries={openingEntries} />
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* 4. Bank Accounts & Inventory */}
                    <TabsContent value="banks" className="grid gap-5 lg:grid-cols-2">
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <LandmarkIcon className="size-4" />
                                    Bank Accounts (Reconciled Balance)
                                </CardTitle>
                                <CardDescription>Enter the reconciled balance per bank account as of {formatDate(cutoffDate)}.</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <form
                                    className="grid gap-3 text-sm"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        bankForm.post('/accounting/opening-balances/banks', {
                                            preserveScroll: true,
                                            onSuccess: () => bankForm.reset('amount', 'reference'),
                                        });
                                    }}
                                >
                                    <div className="grid gap-1.5">
                                        <Label>Bank Account *</Label>
                                        <Select
                                            value={bankForm.data.bank_account_id}
                                            onValueChange={(v) => bankForm.setData('bank_account_id', v)}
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
                                        <InputError message={bankForm.errors.bank_account_id} />
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Reconciled Balance (₱) *</Label>
                                            <Input
                                                type="number"
                                                min="0.01"
                                                step="0.01"
                                                value={bankForm.data.amount}
                                                onChange={(e) => bankForm.setData('amount', e.target.value)}
                                                className="text-right font-mono"
                                            />
                                            <InputError message={bankForm.errors.amount} />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Reference</Label>
                                            <Input
                                                value={bankForm.data.reference}
                                                onChange={(e) => bankForm.setData('reference', e.target.value)}
                                                placeholder="Statement ref"
                                                className="font-mono"
                                            />
                                        </div>
                                    </div>
                                    <Button type="submit" disabled={bankForm.processing}>
                                        <PlusIcon className="size-4" />
                                        Record opening bank balance
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <PackageIcon className="size-4" />
                                    Inventory (From Inventory System Database)
                                </CardTitle>
                                <CardDescription>
                                    Not entered manually. Comes directly from the Inventory database.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-3 text-sm">
                                {!isProductEntity ? (
                                    <p className="text-muted-foreground">
                                        Product inventory from the optical database is held and posted under{' '}
                                        <strong>{productEntityCode === 'JAM_OPTICUS' ? 'JAM Opticus' : productEntityCode}</strong>. Switch company to
                                        post the Dec 31, 2026 opening inventory balance.
                                    </p>
                                ) : openingInventoryEntry ? (
                                    <div className="space-y-3">
                                        <div className="flex items-start gap-2.5 rounded-lg border border-emerald-500/30 bg-emerald-500/5 p-3.5 text-emerald-700 dark:text-emerald-400">
                                            <CheckCircle2Icon className="mt-0.5 size-4 shrink-0" />
                                            <div className="space-y-0.5">
                                                <p className="font-medium">Opening inventory posted to GL (1200–1204, 1209)</p>
                                                <p className="text-xs opacity-90">
                                                    Entry <span className="font-mono font-semibold">{openingInventoryEntry.entry_no}</span> · ₱
                                                    {formatAmount(openingInventoryEntry.total_debit)} ({openingInventoryEntry.status})
                                                </p>
                                            </div>
                                        </div>
                                        {inventoryStock && (
                                            <div className="bg-muted/30 space-y-1.5 rounded-lg border p-3.5 text-xs">
                                                <div className="flex justify-between">
                                                    <span className="text-muted-foreground">Current live items in optical DB:</span>
                                                    <span className="font-mono font-semibold">{inventoryStock.on_hand_total ?? 0}</span>
                                                </div>
                                                <div className="flex justify-between">
                                                    <span className="text-muted-foreground">Current live valuation:</span>
                                                    <span className="font-mono font-semibold">
                                                        ₱{formatAmount(inventoryStock.on_hand_value_total ?? 0)}
                                                    </span>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                ) : inventoryStock ? (
                                    <div className="space-y-3">
                                        <div className="bg-muted/30 space-y-2 rounded-lg border p-4">
                                            <div className="flex justify-between">
                                                <span className="text-muted-foreground">Items on hand in Optical DB:</span>
                                                <span className="font-mono font-semibold">{inventoryStock.on_hand_total ?? 0}</span>
                                            </div>
                                            <div className="flex justify-between">
                                                <span className="text-muted-foreground">Total stock value (decoded cost):</span>
                                                <span className="font-mono text-lg font-semibold">
                                                    ₱{formatAmount(inventoryStock.on_hand_value_total ?? 0)}
                                                </span>
                                            </div>
                                        </div>
                                        <InputError message={(inventoryForm.errors as Record<string, string>).inventory} />
                                        <Button
                                            type="button"
                                            disabled={inventoryForm.processing || (inventoryStock.on_hand_value_total ?? 0) <= 0}
                                            onClick={() =>
                                                inventoryForm.post('/accounting/opening-balances/inventory', {
                                                    preserveScroll: true,
                                                })
                                            }
                                        >
                                            <PackageIcon className="size-4" />
                                            Post Opening Inventory as of {formatDate(cutoffDate)}
                                        </Button>
                                    </div>
                                ) : (
                                    <p className="text-muted-foreground">
                                        Optical database connection is not available yet. Once connected, live stock valuation will appear here so you
                                        can post Dr Inventory by category / Cr 3300 Opening Balance Equity as of {formatDate(cutoffDate)}.
                                    </p>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    {/* 5. All Other Accounts */}
                    <TabsContent value="other" className="grid gap-5 lg:grid-cols-[400px_1fr]">
                        <Card className="self-start">
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2 text-base">
                                    <ScaleIcon className="size-4" />
                                    All Other Accounts
                                </CardTitle>
                                <CardDescription>One balance per account as of {formatDate(cutoffDate)}.</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <form
                                    className="grid gap-3 text-sm"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        accountForm.post('/accounting/opening-balances/accounts', {
                                            preserveScroll: true,
                                            onSuccess: () => accountForm.reset('amount', 'memo'),
                                        });
                                    }}
                                >
                                    <div className="grid gap-1.5">
                                        <Label>Account *</Label>
                                        <Combobox
                                            options={accounts.map((a) => ({ id: a.id, name: `${a.code} · ${a.name}` }))}
                                            value={accountForm.data.account_id}
                                            onValueChange={(v) => accountForm.setData('account_id', v)}
                                            placeholder="Select GL account…"
                                        />
                                        <InputError message={accountForm.errors.account_id} />
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="grid gap-1.5">
                                            <Label>Side *</Label>
                                            <Select
                                                value={accountForm.data.side}
                                                onValueChange={(v) => accountForm.setData('side', v as 'debit' | 'credit')}
                                            >
                                                <SelectTrigger>
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="debit">Debit</SelectItem>
                                                    <SelectItem value="credit">Credit</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label>Amount (₱) *</Label>
                                            <Input
                                                type="number"
                                                min="0.01"
                                                step="0.01"
                                                value={accountForm.data.amount}
                                                onChange={(e) => accountForm.setData('amount', e.target.value)}
                                                className="text-right font-mono"
                                            />
                                            <InputError message={accountForm.errors.amount} />
                                        </div>
                                    </div>
                                    <Button type="submit" disabled={accountForm.processing}>
                                        <PlusIcon className="size-4" />
                                        Record account opening balance
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Recent Opening Journal Postings</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <OpeningEntriesTable entries={openingEntries} />
                            </CardContent>
                        </Card>
                    </TabsContent>
                </Tabs>
            </PageBody>
        </AppLayout>
    );
}

function OpeningEntriesTable({
    entries,
}: {
    entries: Array<{
        id: number;
        entry_no: string;
        entry_date: string;
        source_type: string;
        reference: string | null;
        memo: string | null;
        total_debit: string;
    }>;
}) {
    if (entries.length === 0) {
        return <p className="text-muted-foreground text-sm">No opening balance entries recorded yet.</p>;
    }
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>Entry No.</TableHead>
                    <TableHead>Reference</TableHead>
                    <TableHead>Description</TableHead>
                    <TableHead className="text-right">Amount</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {entries.map((e) => (
                    <TableRow key={e.id}>
                        <TableCell className="font-mono text-xs">{e.entry_no}</TableCell>
                        <TableCell className="font-mono text-xs">{e.reference ?? '—'}</TableCell>
                        <TableCell className="text-xs">{e.memo}</TableCell>
                        <TableCell className="text-right font-mono">{formatAmount(e.total_debit)}</TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}
