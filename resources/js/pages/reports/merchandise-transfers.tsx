import { ConfirmDialog } from '@/components/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { DatePicker } from '@/components/ui/date-picker';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowRightLeft, ChevronDown, Download, Info, PackageOpen, Search } from 'lucide-react';
import { useState } from 'react';

type Page<T> = { data: T[]; total: number; current_page: number; last_page: number; prev_page_url: string | null; next_page_url: string | null };
type Line = { id: string; code: string; stock: string; quantity: number; price: number; cost: number | null };
type Movement = {
    uuid: string;
    reference: string;
    status: string;
    date: string;
    actor: number | null;
    delta: number;
    reason: string | null;
    lines: Line[];
    review: boolean;
    document: string | null;
    jamApproved: boolean;
    clinicApproved: boolean;
    canApprove: boolean;
};
type Transfer = { uuid: string; slip: string; date: string; total: number; posted: number; paid: number; events: Movement[] };
type PriorOrder = {
    order_id: number;
    slip: string;
    ordered_at: string;
    units: number;
    released: number;
    value_cents: number | null;
    items: { stock: string; code: string | null; quantity: number; shared: boolean; preorder: boolean; value: number | null }[];
};
type Props = {
    historyRows: Page<PriorOrder>;
    historySummary: { orders: number; released: number; units: number; valued: number; captured: string | null };

    pendingValuation: { slip: string; order_id: number; stock: string; code: string }[];
    valuationAsOf: string | null;
    valuationOffline: boolean;
    clinics: Record<string, string>;
    selected: string;
    enabled: boolean;
    units: number;
    filters: Record<string, string | null>;
    totals: Record<string, number>;
    rows: Page<Transfer>;
    canConvert: boolean;
    routeEnabled: boolean;
    canPost: boolean;
    approve: boolean;
    jam: boolean;
    banks: Record<string, Record<string, string>>;
    payments: Page<{ reference: string; date: string; amount: number; reversible: boolean }>;
    reconciliation: { matched: boolean; jam: number; clinic: number; documents: number };
};
const url = '/clinic-transfers';
const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const money = (cents: number) => currency.format(cents / 100);
const panel = 'rounded-xl border bg-card shadow-sm';
function Pager({ page }: { page: Page<unknown> }) {
    if (page.last_page <= 1) return null;
    return (
        <nav className="flex items-center justify-end gap-3 border-t p-3">
            {page.prev_page_url && (
                <Link className="underline" href={page.prev_page_url}>
                    Previous
                </Link>
            )}
            Page {page.current_page} of {page.last_page}
            {page.next_page_url && (
                <Link className="underline" href={page.next_page_url}>
                    Next
                </Link>
            )}
        </nav>
    );
}
function status(row: Transfer) {
    if (row.events.some((e) => e.status !== 'posted') || row.total !== row.posted) return 'Pending';
    if (row.paid > row.posted) return 'Credit';
    if (!row.total) return 'Reversed';
    if (row.posted === row.paid) return 'Settled';
    return row.paid ? 'Partial' : 'Unpaid';
}
function OrderHistory({ props, query }: { props: Props; query: URLSearchParams }) {
    const { historySummary: stats, historyRows: page, selected, clinics } = props;
    if (!Number(stats.orders)) return null;
    const basis = selected === 'A_JAMORA' ? 'wholesale prices' : 'inventory costs';
    return (
        <section className={panel + ' overflow-hidden'}>
            <div className="flex flex-wrap items-center justify-between gap-3 p-4">
                <div>
                    <h2 className="font-semibold">Historical merchandise · JAM Opticus → {clinics[selected]}</h2>
                    <p className="text-muted-foreground mt-1">
                        {Number(stats.orders).toLocaleString()} orders · {Number(stats.units).toLocaleString()} units · {stats.released} released ·{' '}
                        {stats.orders - stats.released} unconfirmed · {stats.orders - stats.valued} with missing values
                    </p>
                </div>
                <a className="inline-flex items-center gap-2 underline" href={url + '?' + query + '&history_csv=1'}>
                    <Download className="size-4" /> History CSV
                </a>
            </div>
            <details open>
                <summary className="bg-muted/40 cursor-pointer border-t px-4 py-3 font-medium">Historical slips and items</summary>
                <p className="text-muted-foreground px-4 py-3 text-xs">
                    Read-only snapshot from {stats.captured?.slice(0, 10)}. Release status comes from each order. Estimates use {basis} on file.
                    Historical orders are excluded from posting and settlement totals.
                </p>
                {page.data.map((row) => (
                    <details key={row.order_id} className="border-t">
                        <summary className="hover:bg-muted/40 cursor-pointer px-4 py-3">
                            <span className="inline-grid w-[94%] grid-cols-2 items-center gap-2 align-middle md:grid-cols-5">
                                <strong>{row.slip}</strong>
                                <span>{row.ordered_at.slice(0, 10)}</span>
                                <span>{row.released ? 'Released' : 'Unconfirmed'}</span>
                                <span>
                                    {row.units} {row.units === 1 ? 'unit' : 'units'}
                                </span>
                                <span className="md:text-right">{row.value_cents === null ? 'Missing ' + basis : money(row.value_cents)}</span>
                            </span>
                        </summary>
                        <div className="bg-muted/30 divide-y px-5">
                            {row.items.map((item, index) => (
                                <div key={index} className="flex flex-wrap items-center gap-3 py-2">
                                    <strong>{item.code || item.stock}</strong>
                                    <span>{item.stock}</span>
                                    <span>Qty {item.quantity}</span>
                                    {item.preorder && <span>Preorder</span>}
                                    {item.shared && <span className="text-amber-700 dark:text-amber-300">Repeated stock ID</span>}
                                    <span className="ml-auto">{item.value === null ? 'Missing value' : money(item.value)}</span>
                                </div>
                            ))}
                        </div>
                    </details>
                ))}
                <Pager page={page} />
            </details>
        </section>
    );
}

function TransferFilters({ clinics, selected, filters }: Pick<Props, 'clinics' | 'selected' | 'filters'>) {
    const [clinic, setClinic] = useState(selected);
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const [slip, setSlip] = useState(filters.slip ?? '');
    const [busy, setBusy] = useState(false);
    const invalid = !!from && !!to && from > to;
    function apply(reset = false) {
        const params: Record<string, string> = { clinic: reset ? selected : clinic };
        if (!reset) {
            if (from) params.from = from;
            if (to) params.to = to;
            if (slip.trim()) params.slip = slip.trim();
        }
        setBusy(true);
        router.get(url, params, { preserveScroll: true, onFinish: () => setBusy(false) });
    }
    return (
        <form
            className={panel + ' space-y-3 p-4'}
            onSubmit={(e) => {
                e.preventDefault();
                if (!busy && !invalid) apply();
            }}
        >
            <div className="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-[1fr_1fr_1fr_1.3fr_auto]">
                <Field className="min-w-0 gap-1.5">
                    <FieldLabel htmlFor="transfer-clinic">Receiving clinic</FieldLabel>
                    <Select value={clinic} onValueChange={setClinic} disabled={Object.keys(clinics).length === 1}>
                        <SelectTrigger id="transfer-clinic" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {Object.entries(clinics).map(([code, name]) => (
                                <SelectItem key={code} value={code}>
                                    {name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Field>
                <Field className="min-w-0 gap-1.5">
                    <FieldLabel htmlFor="transfer-from">From</FieldLabel>
                    <DatePicker id="transfer-from" placeholder="Start date" value={from} onChange={setFrom} />
                </Field>
                <Field className="min-w-0 gap-1.5" data-invalid={invalid}>
                    <FieldLabel htmlFor="transfer-to">To</FieldLabel>
                    <DatePicker id="transfer-to" placeholder="End date" value={to} onChange={setTo} />
                </Field>
                <Field className="min-w-0 gap-1.5">
                    <FieldLabel htmlFor="transfer-slip">Job slip</FieldLabel>
                    <div className="relative">
                        <Search aria-hidden className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                        <Input
                            id="transfer-slip"
                            type="search"
                            className="pl-9"
                            maxLength={80}
                            value={slip}
                            onChange={(e) => setSlip(e.target.value)}
                            placeholder="Search by slip"
                        />
                    </div>
                </Field>
                <div className="flex gap-2 sm:col-span-2 sm:justify-end xl:col-span-1">
                    <Button type="submit" className="flex-1 sm:flex-none" disabled={invalid || busy}>
                        {busy ? 'Loading…' : 'Apply filters'}
                    </Button>
                    <Button type="button" variant="outline" disabled={busy} onClick={() => apply(true)}>
                        Reset
                    </Button>
                </div>
            </div>
            {invalid && <FieldError>Choose an end date on or after the start date.</FieldError>}
        </form>
    );
}

function useTransferConfirmation() {
    const [action, setAction] = useState<{ form: HTMLFormElement; path: string; message: string; label: string; data: FormData } | null>(null);
    const [busy, setBusy] = useState(false);
    function post(form: HTMLFormElement, path: string, label: string, message: string) {
        if (!busy) setAction({ form, path, message, label, data: new FormData(form) });
    }
    const dialog = (
        <ConfirmDialog
            open={!!action}
            onOpenChange={(open) => {
                if (!open && !busy) setAction(null);
            }}
            title={action?.label ?? 'Confirm transfer'}
            description={action?.message ?? ''}
            confirmLabel={action?.label}
            loading={busy}
            onConfirm={() => {
                if (!action || busy) return;
                setBusy(true);
                router.post(action.path, action.data, {
                    preserveScroll: true,
                    onSuccess: () => action.form.reset(),
                    onFinish: () => {
                        setBusy(false);
                        setAction(null);
                    },
                });
            }}
        />
    );
    return { post, dialog, busy };
}
function Settlement({ rows, banks, selected, clinics, post, busy }: Props & Pick<ReturnType<typeof useTransferConfirmation>, 'post' | 'busy'>) {
    const eligible = rows.data.filter((row) => Math.min(row.posted, row.total) > row.paid);
    const [total, setTotal] = useState('');
    const [amounts, setAmounts] = useState<Record<string, string>>({});
    const [accounts, setAccounts] = useState<Record<string, string>>({});
    const allocated = eligible.reduce((sum, row) => sum + Math.round(Number(amounts[row.uuid] || 0) * 100), 0);
    const difference = Math.round(Number(total) * 100) - allocated;
    if (!eligible.length) return null;
    return (
        <details className={panel + ' p-4'}>
            <summary className="cursor-pointer font-semibold">Record a clinic repayment</summary>
            <form
                className="mt-4 space-y-4"
                onReset={() => {
                    setTotal('');
                    setAmounts({});
                    setAccounts({});
                }}
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!difference && allocated > 0)
                        post(
                            e.currentTarget,
                            url + '/settle',
                            'Post repayment',
                            'Post ' + money(allocated) + ' from ' + clinics[selected] + ' to JAM Opticus?',
                        );
                }}
            >
                <input type="hidden" name="clinic" value={selected} />
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Field className="gap-1.5">
                        <FieldLabel htmlFor="payment-reference">Payment reference</FieldLabel>
                        <Input id="payment-reference" name="reference" maxLength={40} placeholder="Receipt or reference no." required />
                    </Field>
                    <Field className="gap-1.5">
                        <FieldLabel htmlFor="payment-total">Payment total (₱)</FieldLabel>
                        <Input
                            id="payment-total"
                            name="total"
                            type="number"
                            inputMode="decimal"
                            placeholder="0.00"
                            min="0.01"
                            step="0.01"
                            value={total}
                            onChange={(e) => setTotal(e.target.value)}
                            required
                        />
                    </Field>
                    {Object.entries(banks).map(([entity, choices]) => {
                        const shared = selected === 'A_JAMORA';
                        if (shared && entity !== 'JAM_OPTICUS') return null;
                        const bank = accounts[entity] ?? '';
                        const incoming = entity === 'JAM_OPTICUS';
                        return (
                            <Field key={entity} className="min-w-0 gap-1.5">
                                <FieldLabel htmlFor={'bank-' + entity}>
                                    {shared ? 'Shared bank for both companies' : incoming ? 'JAM receives into' : 'Clinic pays from'}
                                </FieldLabel>
                                <Select required value={bank} onValueChange={(v) => setAccounts((prev) => ({ ...prev, [entity]: v }))}>
                                    <SelectTrigger className="w-full" id={'bank-' + entity}>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {Object.entries(choices)
                                            .filter(([id]) => !shared || banks[selected]?.[id])
                                            .map(([id, name]) => (
                                                <SelectItem key={id} value={id}>
                                                    {name}
                                                </SelectItem>
                                            ))}
                                    </SelectContent>
                                </Select>
                                {shared && <input type="hidden" name="bank_out" value={bank} />}
                                {bank && <input type="hidden" name={incoming ? 'bank_in' : 'bank_out'} value={bank} />}
                            </Field>
                        );
                    })}
                </div>
                <fieldset className="divide-y">
                    <legend className="pb-2 font-medium">Allocate to transfers on this page</legend>
                    {eligible.map((row) => {
                        const limit = Math.min(row.total, row.posted) - row.paid;
                        return (
                            <div key={row.uuid} className="flex flex-wrap items-center gap-3 py-2">
                                <FieldLabel className="mr-auto flex-col items-start gap-0.5" htmlFor={'allocation-' + row.uuid}>
                                    {row.slip}
                                    <span className="text-muted-foreground text-xs font-normal">Up to {money(limit)}</span>
                                </FieldLabel>
                                <Input
                                    id={'allocation-' + row.uuid}
                                    className="w-36 text-right"
                                    type="number"
                                    inputMode="decimal"
                                    placeholder="0.00"
                                    step="0.01"
                                    min="0"
                                    max={limit / 100}
                                    name={'amounts[' + row.uuid + ']'}
                                    value={amounts[row.uuid] ?? ''}
                                    onChange={(e) => setAmounts({ ...amounts, [row.uuid]: e.target.value })}
                                />
                            </div>
                        );
                    })}
                </fieldset>
                <div className="bg-muted/50 flex flex-wrap items-center justify-between gap-3 rounded-lg p-3">
                    <div aria-live="polite">
                        <strong>Allocated {money(allocated)}</strong>
                        {total && (
                            <p className={difference < 0 ? 'text-destructive' : 'text-muted-foreground'}>
                                {difference < 0 ? 'Over by ' : difference ? 'Remaining ' : 'Fully allocated'}
                                {difference !== 0 && money(Math.abs(difference))}
                            </p>
                        )}
                    </div>
                    <Button type="submit" disabled={busy || !allocated || difference !== 0}>
                        Post repayment
                    </Button>
                </div>
            </form>
        </details>
    );
}
export default function MerchandiseTransfers(props: Props) {
    const { clinics, selected, units, enabled, filters, totals, rows } = props;
    const { errors } = usePage().props;
    const { post, dialog, busy } = useTransferConfirmation();
    const clinic = clinics[selected];
    const query = new URLSearchParams({ clinic: selected });
    for (const [key, value] of Object.entries(filters)) if (value) query.set(key, value);
    const [open, setOpen] = useState<string | null>(null);
    const metrics = [
        ['Transferred', units.toLocaleString() + ' net units'],
        ['Pending', 'Awaiting posting'],
        ['Settled', 'Clinic repayments'],
        ['Outstanding', 'Posted balance due'],
    ];
    return (
        <AppLayout breadcrumbs={[{ title: 'Merchandise Transfers', href: url }]}>
            <Head title="Merchandise Transfers" />
            {dialog}
            <main className="min-w-0 space-y-5 p-4 text-sm tabular-nums sm:p-6">
                <header className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Merchandise Transfers</h1>
                        <p className="text-muted-foreground mt-1 flex flex-wrap items-center gap-2">
                            JAM Opticus <ArrowRightLeft className="size-4" /> {clinic} ·{' '}
                            {selected === 'A_JAMORA' ? 'Trade receivable / payable' : 'Due from / due to'}
                        </p>
                    </div>
                    <Button asChild variant="outline">
                        <a href={url + '?' + query + '&export=1'}>
                            <Download />
                            Export CSV
                        </a>
                    </Button>
                </header>
                {props.valuationOffline && (
                    <p role="alert">Optical could not refresh pending valuations. Any listed items are from the last successful check.</p>
                )}
                {props.pendingValuation.length > 0 && (
                    <section role="status" className="rounded-xl border border-amber-500/40 bg-amber-500/10 p-4">
                        <h2 className="font-semibold">Pending Valuation ({props.pendingValuation.length} items)</h2>
                        <p className="my-2">
                            In Optical, open Merchandise Transfers in the JAM Opticus workspace and enter VAT-inclusive wholesale prices. The next
                            sync will bring in completed transfers for review.
                        </p>
                        <ul className="max-h-52 divide-y overflow-auto">
                            {props.pendingValuation.map((item) => (
                                <li className="flex flex-wrap gap-4 py-2" key={item.stock}>
                                    <strong>{item.slip || 'Order ' + item.order_id}</strong>
                                    <span>Item {item.code}</span>
                                    <span className="text-muted-foreground">{item.stock}</span>
                                </li>
                            ))}
                        </ul>
                        <small>
                            All {clinic} orders as of {props.valuationAsOf}. Unvalued items are excluded from totals.
                        </small>
                    </section>
                )}
                {Object.keys(errors).length > 0 && (
                    <p className="text-destructive" role="alert">
                        {Object.values(errors).join(' ')}
                    </p>
                )}
                {(!enabled || !props.routeEnabled) && (
                    <p className="flex gap-2 rounded-lg bg-amber-400/15 p-3">
                        <Info className="size-5 shrink-0" />
                        {!enabled ? 'Automatic transfer sync is off. ' : ''}
                        {!props.routeEnabled ? 'Posting is disabled for this clinic.' : ''}
                    </p>
                )}
                <TransferFilters key={query.toString()} clinics={clinics} selected={selected} filters={filters} />
                <OrderHistory props={props} query={query} />
                <h2 className="font-semibold">Current transfer totals</h2>
                <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    {metrics.map(([label, detail]) => (
                        <Card key={label} className={'gap-1 p-4' + (label === 'Outstanding' ? ' border-amber-400 bg-amber-400/10' : '')}>
                            <h2 className="font-medium">{label}</h2>
                            <div className="text-2xl font-semibold tracking-tight break-all">{money(totals[label])}</div>
                            <p className="text-muted-foreground text-xs">{detail}</p>
                        </Card>
                    ))}
                </section>
                <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
                    {['Issued', 'Returned', 'Credit'].map((k) => (
                        <span key={k}>
                            {k} <strong>{money(totals[k])}</strong>
                        </span>
                    ))}
                    <span className="text-muted-foreground text-xs">Balances reflect all activity on transfers opened in the selected period.</span>
                </div>
                {props.canConvert && (
                    <form className="flex flex-wrap items-end gap-2" action="/clinic-conversion">
                        <Field className="w-full gap-1.5 sm:w-56">
                            <FieldLabel htmlFor="conversion-order">Open POS order ID</FieldLabel>
                            <Input id="conversion-order" name="order_id" required type="number" min="1" placeholder="Enter order ID" />
                        </Field>
                        <Button variant="outline">Review for conversion</Button>
                    </form>
                )}
                {props.approve && <Settlement post={post} busy={busy} key={query.toString() + rows.current_page} {...props} />}
                <section className={panel + ' overflow-hidden'}>
                    <h2 className="border-b p-4 text-base font-semibold">
                        Current transfers <span className="text-muted-foreground ml-1 text-sm font-normal">({rows.total.toLocaleString()})</span>
                    </h2>
                    {!rows.data.length && (
                        <div className="p-10 text-center">
                            <PackageOpen className="text-muted-foreground mx-auto mb-3 size-8" />
                            <h3 className="font-medium">No current transfers found</h3>
                            <p className="text-muted-foreground mt-1">
                                {Object.values(filters).some(Boolean)
                                    ? 'Try a different date range or job slip.'
                                    : 'Transfers for ' + clinic + ' will appear here.'}
                            </p>
                        </div>
                    )}
                    {rows.data.map((row) => {
                        const state = status(row);
                        return (
                            <article key={row.uuid} className="border-b last:border-0">
                                <button
                                    type="button"
                                    className="hover:bg-muted/50 grid w-full grid-cols-2 items-center gap-3 p-4 text-left md:grid-cols-[1.5fr_1fr_1fr_1fr_1fr_auto]"
                                    aria-expanded={open === row.uuid}
                                    onClick={() => setOpen(open === row.uuid ? null : row.uuid)}
                                >
                                    <span className="font-semibold break-all">
                                        {row.slip}
                                        <small className="text-muted-foreground block font-normal">{row.date.slice(0, 10)}</small>
                                    </span>
                                    <Badge
                                        variant="secondary"
                                        className={
                                            state === 'Pending'
                                                ? 'bg-amber-400/20'
                                                : state === 'Settled'
                                                  ? 'bg-emerald-400/20'
                                                  : state === 'Credit'
                                                    ? 'bg-sky-400/20'
                                                    : ''
                                        }
                                    >
                                        {state}
                                    </Badge>
                                    {Object.entries({ Transferred: row.total, Settled: row.paid, Balance: row.posted - row.paid }).map(([k, v]) => (
                                        <span key={k} className="font-medium break-all">
                                            <small className="text-muted-foreground block font-normal">{k}</small>
                                            {money(v)}
                                        </span>
                                    ))}
                                    <ChevronDown className={'size-4 justify-self-end ' + (open === row.uuid ? 'rotate-180' : '')} />
                                </button>
                                {open === row.uuid && (
                                    <div className="bg-muted/40 space-y-3 p-4">
                                        <div className="flex flex-wrap gap-4">
                                            Posted {money(row.posted)} <span>Pending {money(row.total - row.posted)}</span>
                                        </div>
                                        {row.events.map((event) => (
                                            <div key={event.uuid} className={panel + ' space-y-3 p-4'}>
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <strong>{event.reference}</strong>
                                                    <Badge variant="outline" className="capitalize">
                                                        {event.status}
                                                    </Badge>
                                                    <span className="text-muted-foreground text-xs">
                                                        {event.date.replace('T', ' ').slice(0, 19)} · Staff {event.actor ?? '—'}
                                                    </span>
                                                    <strong className="ml-auto">{money(event.delta)}</strong>
                                                </div>
                                                {event.reason && <p>Return reason · {event.reason}</p>}
                                                {event.lines.map((line) => (
                                                    <div key={line.id + line.stock + line.quantity} className="border-t pt-3">
                                                        <div className="flex flex-wrap justify-between gap-2">
                                                            <span>
                                                                {line.quantity > 0 ? 'Issued' : 'Returned'} · {line.code} {line.stock}
                                                            </span>
                                                            <span>
                                                                {line.quantity} × {money(line.price)}
                                                            </span>
                                                        </div>
                                                        {props.canPost && event.review && (
                                                            <small>Carrying cost · {line.cost === null ? 'Missing' : money(line.cost)}</small>
                                                        )}
                                                    </div>
                                                ))}
                                                <p>
                                                    JAM {event.jamApproved ? 'approved' : 'pending'} · Clinic{' '}
                                                    {event.clinicApproved ? 'approved' : 'pending'}
                                                </p>
                                                <p>
                                                    {event.review ? 'Wholesale sale including VAT' : 'Branch transfer at cost'} {event.document}
                                                </p>
                                                {event.canApprove && (
                                                    <form
                                                        className="grid gap-3"
                                                        onSubmit={(e) => {
                                                            e.preventDefault();
                                                            post(
                                                                e.currentTarget,
                                                                url + '/' + event.uuid + '/approve',
                                                                'Approve transfer',
                                                                'Approve ' +
                                                                    event.reference +
                                                                    ' at ' +
                                                                    money(event.delta) +
                                                                    ' for ' +
                                                                    (props.jam ? 'JAM Opticus' : clinic) +
                                                                    '? The second approval posts both journals.',
                                                            );
                                                        }}
                                                    >
                                                        {event.review && props.jam && (
                                                            <Field>
                                                                <FieldLabel htmlFor={'document-' + event.uuid}>
                                                                    JAM wholesale invoice or adjustment number
                                                                </FieldLabel>
                                                                <Input
                                                                    id={'document-' + event.uuid}
                                                                    name="wholesale_reference"
                                                                    maxLength={80}
                                                                    required
                                                                />
                                                            </Field>
                                                        )}
                                                        <Button type="submit" disabled={busy} className="w-fit">
                                                            Approve for {props.jam ? 'JAM Opticus' : clinic}
                                                        </Button>
                                                    </form>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </article>
                        );
                    })}
                    <Pager page={rows} />
                </section>
                <section className={panel + ' space-y-3 p-4'}>
                    <h2 className="font-semibold">Reconciliation · all dates</h2>
                    <p>
                        {props.reconciliation.matched ? 'Balanced' : 'Review mismatch'} · JAM {money(props.reconciliation.jam)} · Clinic{' '}
                        {money(props.reconciliation.clinic)} · Documents {money(props.reconciliation.documents)}
                    </p>
                    <h2 className="font-semibold">Settlement history · all dates</h2>
                    {!props.payments.total && <p>No repayments recorded.</p>}
                    {props.payments.data.map((p) => (
                        <div className="flex flex-wrap items-center gap-3 border-t pt-3" key={p.reference}>
                            {p.date} · {p.reference} · {money(p.amount)}
                            {p.reversible && (
                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        post(
                                            e.currentTarget,
                                            url + '/settle',
                                            'Reverse payment',
                                            'Reverse payment ' + p.reference + ' for ' + money(p.amount) + '?',
                                        );
                                    }}
                                >
                                    <input type="hidden" name="reference" value={p.reference} />
                                    <input type="hidden" name="clinic" value={selected} />
                                    <input type="hidden" name="reverse" value="1" />
                                    <Button variant="outline" type="submit" disabled={busy}>
                                        Reverse payment
                                    </Button>
                                </form>
                            )}
                        </div>
                    ))}
                    <Pager page={props.payments} />
                </section>
            </main>
        </AppLayout>
    );
}
