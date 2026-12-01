<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\CollectionReceipt;
use App\Models\CostCenter;
use App\Models\InvoiceReceivable;
use App\Models\Partner;
use App\Services\Accounting\CashMovementService;
use App\Services\Billing\CollectionReceiptService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Section 4 of the JAM Accounting System specification:
 *  - Every payment is a collection receipt applied to one or more open invoices.
 *  - Never entered as a new sale.
 *  - Supports Cash, Cheque, Post-dated cheque (PDC), Card, GCash, Bank transfer, plus BIR 2307 tax withheld.
 */
class CollectionsController extends Controller
{
    public function __construct(protected CollectionReceiptService $collections) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim((string) $request->get('search', '')),
            'cost_center_id' => $request->integer('cost_center_id') ?: null,
            'payment_method' => $request->get('payment_method'),
            'cheque_status' => $request->get('cheque_status'),
            'with_2307' => $request->boolean('with_2307'),
            'date_from' => $request->get('date_from'),
            'date_to' => $request->get('date_to'),
        ];

        $query = CollectionReceipt::query()
            ->with([
                'partner:id,code,name,type,tin',
                'costCenter:id,code,name',
                'bankAccount:id,code,name',
                'journalEntry:id,entry_no,status',
                'payments.invoice:id,invoice_no,bir_si_or_no,job_slip_no',
            ])
            ->when($filters['search'] !== '', fn ($q) => $q->where(function ($q) use ($filters) {
                $term = "%{$filters['search']}%";
                $q->where('receipt_no', 'like', $term)
                    ->orWhere('reference', 'like', $term)
                    ->orWhere('cheque_bank', 'like', $term)
                    ->orWhereHas('partner', fn ($p) => $p->where('name', 'like', $term)->orWhere('code', 'like', $term));
            }))
            ->when($filters['cost_center_id'], fn ($q, $cc) => $q->where('cost_center_id', $cc))
            ->when($filters['payment_method'], fn ($q, $m) => $q->where('payment_method', $m))
            ->when($filters['cheque_status'], fn ($q, $s) => $q->where('cheque_status', $s))
            ->when($filters['with_2307'], fn ($q) => $q->where('tax_withheld', '>', 0))
            ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('receipt_date', '>=', $d))
            ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('receipt_date', '<=', $d));

        $openReceivables = InvoiceReceivable::query()
            ->with(['invoice:id,invoice_no,bir_si_or_no,job_slip_no,invoice_date,cost_center_id,status', 'partner:id,code,name,type'])
            ->whereIn('status', ['open', 'partially_paid'])
            ->where('balance_due', '>', 0)
            ->whereHas('invoice', fn ($q) => $q->whereIn('status', ['confirmed', 'partially_paid']))
            ->orderBy('id')
            ->get()
            ->map(fn (InvoiceReceivable $r) => [
                'id' => $r->id,
                'invoice_id' => $r->invoice_id,
                'invoice_no' => $r->invoice?->bir_si_or_no ?: $r->invoice?->invoice_no,
                'system_invoice_no' => $r->invoice?->invoice_no,
                'job_slip_no' => $r->invoice?->job_slip_no,
                'invoice_date' => $r->invoice?->invoice_date?->toDateString(),
                'cost_center_id' => $r->invoice?->cost_center_id,
                'partner_id' => $r->partner_id,
                'partner_name' => $r->partner?->name,
                'role' => $r->role,
                'amount_billed' => (float) $r->amount_billed,
                'amount_paid' => (float) $r->amount_paid,
                'balance_due' => (float) $r->balance_due,
            ])
            ->values();

        $monthStart = Carbon::now('Asia/Manila')->startOfMonth()->toDateString();
        $base = CollectionReceipt::query()->where('status', 'posted');

        return Inertia::render('billing/collections/page', [
            'receipts' => $query->orderByDesc('receipt_date')->orderByDesc('id')->paginate($this->perPage($request))->withQueryString(),
            'filters' => $filters,
            'costCenters' => CostCenter::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'partners' => Partner::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']),
            'openReceivables' => $openReceivables,
            'bankAccounts' => BankAccount::query()->active()->orderBy('code')->get(['id', 'code', 'name', 'bank_name']),
            'paymentMethods' => CashMovementService::METHODS,
            'nextReceiptNo' => $this->collections->nextReceiptNo(),
            'summary' => [
                'collectedMtd' => round((float) (clone $base)->whereDate('receipt_date', '>=', $monthStart)->sum('amount_received'), 2),
                'withheldMtd' => round((float) (clone $base)->whereDate('receipt_date', '>=', $monthStart)->sum('tax_withheld'), 2),
                'chequesOnHand' => round((float) (clone $base)->whereIn('payment_method', ['cheque', 'check', 'pdc'])->whereIn('cheque_status', ['on_hand', 'matured'])->sum('amount_received'), 2),
                'pdcCount' => (clone $base)->where('payment_method', 'pdc')->where('cheque_status', 'on_hand')->count(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $hasBranches = CostCenter::query()->where('is_active', true)->exists();
        $isChequeMethod = in_array($request->input('payment_method'), ['cheque', 'pdc'], true);

        $data = $request->validate([
            'cost_center_id' => [$hasBranches ? 'required' : 'nullable', 'integer', 'exists:cost_centers,id'],
            'receipt_no' => ['nullable', 'string', 'max:100'],
            'receipt_date' => ['required', 'date'],
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'payment_method' => ['required', 'string', Rule::in(CashMovementService::LEGACY_METHODS)],
            'amount_received' => ['required', 'numeric', 'min:0'],
            'tax_withheld' => ['nullable', 'numeric', 'min:0'],
            'bir_2307_received' => ['nullable', 'boolean'],
            'reference' => ['nullable', 'string', 'max:120'],
            'cheque_bank' => [$isChequeMethod ? 'required' : 'nullable', 'string', 'max:120'],
            'cheque_date' => [$isChequeMethod ? 'required' : 'nullable', 'date'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'allocations.*.invoice_receivable_id' => ['nullable', 'integer', 'exists:invoice_receivables,id'],
            'allocations.*.amount_applied' => ['required', 'numeric', 'min:0.01'],
        ], [
            'cheque_bank.required' => 'Enter the issuing bank for a cheque or post-dated cheque.',
            'cheque_date.required' => 'Enter the cheque date.',
        ]);

        $receipt = $this->collections->create($data, (int) $request->user()->id);

        return redirect()->back()->with('status', 'Collection receipt '.$receipt->receipt_no.' (₱'.number_format((float) $receipt->amount_received, 2).') recorded.');
    }

    public function maturePdc(Request $request, CollectionReceipt $receipt): RedirectResponse
    {
        $data = $request->validate([
            'maturity_date' => ['nullable', 'date'],
        ]);

        $this->collections->maturePdc($receipt, $data['maturity_date'] ?? null, (int) $request->user()->id);

        return redirect()->back()->with('status', 'Post-dated cheque #'.$receipt->reference.' moved to Cheques on Hand.');
    }

    public function toggle2307(Request $request, CollectionReceipt $receipt): RedirectResponse
    {
        $receipt->update(['bir_2307_received' => ! $receipt->bir_2307_received]);

        return redirect()->back()->with('status', 'BIR Form 2307 status updated for '.$receipt->receipt_no.'.');
    }
}
