<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\CostCenter;
use App\Models\CustomerDeposit;
use App\Models\Entity;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Partner;
use App\Services\Accounting\CashMovementService;
use App\Services\Billing\InvoiceService;
use App\Services\Optical\ClinicValuation;
use App\Services\Optical\OpticalRouter;
use App\Services\Optical\OpticalSource;
use App\Support\EntityContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InvoicesController extends Controller
{
    public const STATUSES = ['draft', 'confirmed', 'partially_paid', 'paid', 'void'];

    public function __construct(
        protected InvoiceService $invoiceService,
        protected OpticalSource $opticalSource,
        protected OpticalRouter $opticalRouter,
    ) {}

    public function index(Request $request): Response
    {
        $tab = $request->get('tab') === 'queue' ? 'queue' : 'invoices';
        $filters = [
            'tab' => $tab,
            'search' => trim((string) $request->get('search', '')),
            'status' => $request->get('status'),
            'pricing_type' => $request->get('pricing_type'),
            'cost_center_id' => $request->integer('cost_center_id') ?: null,
            'date_from' => $request->get('date_from'),
            'date_to' => $request->get('date_to'),
            'overdue' => $request->boolean('overdue'),
            'queue_search' => trim((string) $request->get('queue_search', '')),
            'queue_branch' => trim((string) $request->get('queue_branch', '')),
        ];
        $pageSize = $this->perPage($request);
        $today = Carbon::now('Asia/Manila')->toDateString();

        $query = Invoice::query()
            ->with(['partner:id,code,name,type', 'costCenter:id,code,name', 'receivables.partner:id,code,name'])
            ->when($filters['search'] !== '', fn ($q) => $q->where(function ($q) use ($filters) {
                $term = "%{$filters['search']}%";
                $q->where('invoice_no', 'like', $term)
                    ->orWhere('bir_si_or_no', 'like', $term)
                    ->orWhere('job_slip_no', 'like', $term)
                    ->orWhereHas('partner', fn ($p) => $p->where('name', 'like', $term)->orWhere('code', 'like', $term))
                    ->orWhereHas('receivables.partner', fn ($p) => $p->where('name', 'like', $term)->orWhere('code', 'like', $term));
            }))
            ->when(in_array($filters['status'], self::STATUSES, true), fn ($q) => $q->where('status', $filters['status']))
            ->when(in_array($filters['pricing_type'], ['retail', 'wholesale'], true), fn ($q) => $q->where('pricing_type', $filters['pricing_type']))
            ->when($filters['cost_center_id'], fn ($q, $cc) => $q->where('cost_center_id', $cc))
            ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('invoice_date', '>=', $d))
            ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('invoice_date', '<=', $d))
            ->when($filters['overdue'], fn ($q) => $q->whereIn('status', ['confirmed', 'partially_paid'])->whereDate('due_date', '<', $today));

        $open = Invoice::query()
            ->whereIn('status', ['confirmed', 'partially_paid'])
            ->when($filters['cost_center_id'], fn ($q, $cc) => $q->where('cost_center_id', $cc));
        $monthStart = Carbon::now('Asia/Manila')->startOfMonth()->toDateString();

        $currentEntity = app(EntityContext::class)->current();
        $opticalMap = is_array($currentEntity?->settings) ? ($currentEntity->settings['optical_map'] ?? null) : null;
        $opticalConnected = $this->opticalSource->isConfigured() && $this->opticalSource->problem() === null;
        $opticalQueue = ['orders' => [], 'total' => 0];
        if ($opticalConnected) {
            [$excludeIds, $excludeSlips] = $this->billedOpticalReferences();
            $opticalQueue = $this->opticalSource->unbilledOrders([
                'search' => $filters['queue_search'],
                'branch' => $filters['queue_branch'],
                'entity_code' => $currentEntity?->code,
                'optical_map' => is_string($opticalMap) ? $opticalMap : null,
                'exclude_ids' => $excludeIds,
                'exclude_slips' => $excludeSlips,
                'limit' => 50,
            ]);
        }

        $queueScopeLabel = $this->queueScopeLabel($currentEntity?->code, is_string($opticalMap) ? $opticalMap : null);

        return Inertia::render('billing/invoices/page', [
            'invoices' => $query->orderByDesc('invoice_date')->orderByDesc('id')->paginate($pageSize)->withQueryString(),
            'filters' => $filters,
            'costCenters' => CostCenter::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'opticalConnected' => $opticalConnected,
            'opticalQueue' => $opticalQueue['orders'],
            'opticalQueueTotal' => $opticalQueue['total'],
            'opticalQueueScopeLabel' => $queueScopeLabel,
            'summary' => [
                'outstanding' => round((float) (clone $open)->sum('balance_due'), 2),
                'overdue' => round((float) (clone $open)->whereDate('due_date', '<', $today)->sum('balance_due'), 2),
                'overdueCount' => (clone $open)->whereDate('due_date', '<', $today)->count(),
                'draftCount' => Invoice::query()->where('status', 'draft')->count(),
                'billedMtd' => round((float) Invoice::query()->where('status', '!=', 'draft')->whereDate('invoice_date', '>=', $monthStart)->sum('total_amount'), 2),
                'collectedMtd' => round((float) InvoicePayment::query()
                    ->whereDate('paid_date', '>=', $monthStart)
                    ->where('payment_method', '!=', 'deposit')
                    ->sum('amount'), 2),
            ],
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $costCenters = CostCenter::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);
        $prefillOrder = null;

        $requestedOrderId = $request->integer('optical_order_id') ?: null;
        $requestedSlip = trim((string) $request->query('job_slip_no', ''));

        if (($requestedOrderId || $requestedSlip !== '') && $this->opticalSource->isConfigured()) {
            $order = $requestedOrderId
                ? ($this->opticalSource->ordersById([$requestedOrderId])[0] ?? null)
                : $this->opticalSource->findOrderBySlip($requestedSlip);

            if ($order) {
                $currentEntity = app(EntityContext::class)->current();
                $expectedEntity = $this->expectedEntityForOrder($order);
                if ($currentEntity && $expectedEntity && (int) $expectedEntity->id !== (int) $currentEntity->id) {
                    $scopeText = ! empty($order['is_wholesale_order']) ? 'Wholesale' : ($order['branch'] ?: 'Retail');

                    return redirect()
                        ->route('billing.invoices.index', ['tab' => 'queue'])
                        ->with('status', "Optical POS order {$order['ts_no']} ({$scopeText}) belongs to {$expectedEntity->name}. Switch company to {$expectedEntity->name} to bill it.");
                }

                $existing = Invoice::query()
                    ->withoutGlobalScope('entity')
                    ->with('entity:id,name')
                    ->where('status', '!=', 'void')
                    ->where(function ($q) use ($order): void {
                        $q->where('optical_order_id', (int) $order['id'])
                            ->orWhere(fn ($sq) => $sq->where('source_system', 'optical')->where('source_id', (string) $order['id']));
                        if (! empty($order['ts_no'])) {
                            $q->orWhere('job_slip_no', (string) $order['ts_no']);
                        }
                    })
                    ->first(['id', 'entity_id', 'invoice_no']);

                if ($existing) {
                    if ($currentEntity && (int) $existing->entity_id === (int) $currentEntity->id) {
                        return redirect()
                            ->route('billing.invoices.show', $existing)
                            ->with('status', "Optical POS order {$order['ts_no']} is already billed on invoice {$existing->invoice_no}.");
                    }

                    return redirect()
                        ->route('billing.invoices.index', ['tab' => 'queue'])
                        ->with('status', "Optical POS order {$order['ts_no']} is already billed under ".($existing->entity?->name ?? 'another company')." on invoice {$existing->invoice_no}.");
                }

                $prefillOrder = $this->buildPrefillFromOpticalOrder($order, $costCenters);
            }
        }

        if ($prefillOrder === null) {
            return redirect()
                ->route('billing.invoices.index', ['tab' => 'queue'])
                ->with('status', 'Sales invoices must be issued from an Optical POS order. Select an unbilled order from the Ready to Bill queue.');
        }

        return Inertia::render('billing/invoices/form/page', [
            'partners' => Partner::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']),
            'costCenters' => $costCenters,
            'items' => [],
            'bankAccounts' => $this->bankAccounts(),
            'paymentMethods' => CashMovementService::METHODS,
            'vatRate' => (float) config('accounting.vat_rate', 0.12),
            'seniorDiscountRate' => InvoiceService::SENIOR_PWD_DISCOUNT_RATE,
            'nextInvoiceNo' => $prefillOrder['issued_si'],
            'prefillOrder' => $prefillOrder,
        ]);
    }

    /**
     * Direct database lookup of a Job Slip / Order (ts_no) from the optical database to prefill the Sales Invoice form.
     */
    public function lookupJobSlip(Request $request): JsonResponse
    {
        $slipNo = trim((string) $request->query('job_slip_no', ''));
        if ($slipNo === '') {
            return response()->json(['order' => null]);
        }

        $order = $this->opticalSource->findOrderBySlip($slipNo);
        if (! $order) {
            return response()->json(['order' => null]);
        }

        $currentEntity = app(EntityContext::class)->current();
        $expectedEntity = $this->expectedEntityForOrder($order);
        if ($currentEntity && $expectedEntity && (int) $expectedEntity->id !== (int) $currentEntity->id) {
            $scopeText = ! empty($order['is_wholesale_order']) ? 'Wholesale' : ($order['branch'] ?: 'Retail');

            return response()->json([
                'order' => null,
                'error' => "Job slip {$order['ts_no']} ({$scopeText}) belongs to {$expectedEntity->name}. Switch company to {$expectedEntity->name} to bill it.",
            ]);
        }

        $costCenters = CostCenter::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);

        return response()->json([
            'order' => $order,
            'prefill' => $this->buildPrefillFromOpticalOrder($order, $costCenters),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $entityId = app(EntityContext::class)->id();

        $hasBranches = CostCenter::query()->where('is_active', true)->exists();

        $data = $request->validate([
            'cost_center_id' => [$hasBranches ? 'required' : 'nullable', 'integer', Rule::exists('cost_centers', 'id')->where('entity_id', $entityId)],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'optical_customer' => ['nullable', 'array'],
            'optical_customer.code' => ['nullable', 'string', 'max:100'],
            'optical_customer.name' => ['nullable', 'string', 'max:255'],
            'optical_customer.type' => ['nullable', 'string', 'in:patient,wholesale,customer'],
            'optical_customer.external_id' => ['nullable', 'string', 'max:100'],
            'invoice_no' => ['required', 'string', 'max:100', Rule::unique('invoices', 'invoice_no')->where('entity_id', $entityId)],
            'bir_si_or_no' => ['nullable', 'string', 'max:100'],
            'job_slip_no' => ['nullable', 'string', 'max:100'],
            'optical_order_id' => ['required', 'integer'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'pricing_type' => ['required', 'string', 'in:retail,wholesale'],
            'is_senior_pwd' => ['boolean'],
            'is_vat_exempt' => ['boolean'],
            'senior_pwd_name' => ['nullable', 'string', 'max:180'],
            'senior_pwd_id_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
            'patient_share' => ['nullable', 'numeric', 'min:0'],
            'payers' => ['nullable', 'array'],
            'payers.*.partner_id' => ['required_with:payers.*.amount', 'nullable', 'integer', 'exists:partners,id'],
            'payers.*.amount' => ['nullable', 'numeric', 'min:0'],
            'post_immediately' => ['nullable', 'boolean'],
            'amount_paid_today' => ['nullable', 'numeric', 'min:0'],
            'payment_payer_id_today' => ['nullable', 'integer', 'exists:partners,id'],
            'payment_method_today' => ['nullable', 'string', Rule::in(CashMovementService::LEGACY_METHODS)],
            'payment_reference_today' => ['nullable', 'string', 'max:120'],
            'cheque_bank_today' => ['nullable', 'string', 'max:120'],
            'cheque_date_today' => ['nullable', 'date'],
            'bank_account_id_today' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'lines' => ['nullable', 'array'],
            'lines.*.description' => ['required_with:lines', 'string', 'max:255'],
            'lines.*.line_type' => ['required_with:lines', 'string', 'in:product,service,edging,repair,eye_exam'],
            'lines.*.inventory_item_id' => ['nullable'],
            'lines.*.optical_item_ref' => ['nullable', 'string', 'max:120'],
            'lines.*.quantity' => ['required_with:lines', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required_with:lines', 'numeric', 'min:0'],
            'lines.*.discount_type' => ['nullable', 'string', Rule::in(InvoiceService::DISCOUNT_TYPES)],
            'lines.*.discount_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_reason' => ['nullable', 'string', 'max:255'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'lines.*.tax_code_id' => ['nullable', 'integer', 'exists:tax_codes,id'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ], [
            'optical_order_id.required' => 'Sales invoices can only be issued from an existing Optical POS order.',
        ], ['lines.*.description' => 'line description', 'lines.*.quantity' => 'quantity', 'lines.*.unit_price' => 'unit price']);

        $posOrder = null;
        $currentEntity = app(EntityContext::class)->current();
        if ($this->opticalSource->isConfigured()) {
            $posOrder = $this->opticalSource->ordersById([(int) $data['optical_order_id']])[0] ?? null;
            if (! $posOrder || ! empty($posOrder['deleted_at'])) {
                return back()->withErrors([
                    'optical_order_id' => 'The selected Optical POS order was not found or has been deleted.',
                ])->withInput();
            }

            if (($posOrder['ownership_version'] ?? 1) == 2 && collect($posOrder['items'])->contains(fn ($item) => empty($item['is_service']))) {
                if (! empty($posOrder['pending_valuation'])) {
                    throw ValidationException::withMessages(['optical_order_id' => 'Pending Valuation. Check Merchandise Transfers for missing wholesale prices before billing.']);
                }
                $doc = DB::table('clinic_documents')->where('order_id', $posOrder['id'])->first();
                if (! empty($posOrder['pending_merchandise']) || ! $doc || $doc->clinic !== $posOrder['accounting_entity_code'] || $doc->revision != ($posOrder['transfer_revision'] ?? 0) || $doc->total_cents != $doc->posted_cents || DB::table('clinic_inbox')->where('transfer', $doc->uuid)->where('status', '!=', 'posted')->exists()) {
                    throw ValidationException::withMessages(['optical_order_id' => 'Review merchandise transfers before billing.']);
                }
            }
            $expectedEntity = $this->expectedEntityForOrder($posOrder);
            if ($currentEntity && $expectedEntity && (int) $expectedEntity->id !== (int) $currentEntity->id) {
                return back()->withErrors([
                    'optical_order_id' => "Optical POS order {$posOrder['ts_no']} belongs to {$expectedEntity->name}. Switch company to {$expectedEntity->name} to bill it.",
                ])->withInput();
            }
        }

        if (empty($data['partner_id']) && ! $posOrder && empty($data['optical_customer']['code'])) {
            return back()->withErrors([
                'partner_id' => 'Please select a patient or customer.',
            ])->withInput();
        }

        $lines = $data['lines'] ?? [];
        $opticalCustomer = $data['optical_customer'] ?? null;
        unset($data['lines'], $data['optical_customer']);

        if ($posOrder) {
            // Optical POS order fields (customer, pricing type, lines, prices, discounts) are strictly read-only.
            $prefill = $this->buildPrefillFromOpticalOrder($posOrder, collect());
            if ($prefill['issued_si'] !== '' && $data['invoice_no'] !== $prefill['issued_si']) {
                throw ValidationException::withMessages(['invoice_no' => 'Use the sales invoice number recorded in Optical.']);
            }
            $data['bir_si_or_no'] = $data['invoice_no'];
            if ($prefill['is_senior_pwd'] && (! filled($data['senior_pwd_name'] ?? null) || ! filled($data['senior_pwd_id_no'] ?? null))) {
                throw ValidationException::withMessages(['senior_pwd_id_no' => 'Enter the name and ID number from the discount card.']);
            }
            $lines = $prefill['lines'];
            if (isset($doc)) {
                $costs = ClinicValuation::costs($doc->uuid);
                foreach ($lines as $index => $line) {
                    if ($line['line_type'] !== 'product') {
                        continue;
                    }
                    $key = $line['transfer_line'] ?? '';
                    if (! isset($costs[$key])) {
                        return back()->withErrors(['optical_order_id' => 'Missing posted acquisition cost for '.$line['description']]);
                    }
                    $lines[$index]['unit_cost'] = number_format($costs[$key] / 100, 2, '.', '');
                    unset($costs[$key]);
                }
                if ($costs) {
                    return back()->withErrors(['optical_order_id' => 'The transfer contains unmatched items. Refresh the order.']);
                }
            }
            if (($posOrder['ownership_version'] ?? 1) == 2) {
                $data['clinic_version'] = 2;
                $data['clinic_revision'] = $posOrder['clinic_revision'];
                $data['clinic_payable'] = $posOrder['payable_total'];
            }
            if (($posOrder['pricing_version'] ?? 1) == 2) {
                $data['clinic_payable'] = $posOrder['payable_total'];
                $data['clinic_vat'] = collect($posOrder['items'])->sum(fn ($line) => $line['pricing_cents']['vat']);
                $data['is_vat_exempt'] = $this->opticalRouter->isVatExempt($posOrder);
            }
            $data['pricing_type'] = $prefill['is_wholesale_order'] ? 'wholesale' : 'retail';
            $data['job_slip_no'] = $prefill['ts_no'] !== '' ? $prefill['ts_no'] : ($data['job_slip_no'] ?? null);
            $data['is_senior_pwd'] = (bool) $prefill['is_senior_pwd'];
            $data['partner_id'] = null;
        }

        if ($lines === []) {
            return back()->withErrors([
                'lines' => 'At least one invoice line is required.',
            ])->withInput();
        }

        $data['is_senior_pwd'] = (bool) ($data['is_senior_pwd'] ?? false);
        $data['is_vat_exempt'] = $data['is_senior_pwd'] || (bool) ($data['is_vat_exempt'] ?? false);
        $data['due_date'] ??= $data['invoice_date'];

        $invoice = DB::transaction(function () use ($data, $lines, $posOrder, $opticalCustomer, $currentEntity, $request) {
            if (empty($data['partner_id']) && $currentEntity) {
                if ($posOrder) {
                    $data['partner_id'] = $this->opticalRouter->partnerFor($posOrder, $currentEntity)->id;
                } elseif (! empty($opticalCustomer['code'])) {
                    $partner = Partner::query()->withoutGlobalScope('entity')->firstOrNew([
                        'entity_id' => $currentEntity->id,
                        'code' => (string) $opticalCustomer['code'],
                    ]);
                    if (! $partner->exists) {
                        $partner->fill([
                            'name' => (string) ($opticalCustomer['name'] ?? $opticalCustomer['code']),
                            'type' => (string) ($opticalCustomer['type'] ?? 'patient'),
                            'external_source' => 'optical',
                            'external_id' => (string) ($opticalCustomer['external_id'] ?? $opticalCustomer['code']),
                            'is_active' => true,
                        ])->save();
                    }
                    $data['partner_id'] = $partner->id;
                }
            }

            if (empty($data['partner_id'])) {
                throw ValidationException::withMessages([
                    'partner_id' => 'Please select a patient or customer.',
                ]);
            }

            return $this->invoiceService->create($data, $lines, (int) $request->user()->id);
        });

        $statusMsg = match (true) {
            $invoice->status === 'draft' => "Invoice {$invoice->invoice_no} saved as draft.",
            default => "Invoice {$invoice->invoice_no} posted to the books.",
        };

        return redirect()->route('billing.invoices.show', $invoice)->with('status', $statusMsg);
    }

    public function show(Invoice $invoice): Response
    {
        $invoice->load([
            'partner',
            'costCenter:id,code,name',
            'lines',
            'receivables.partner:id,code,name,type',
            'payments' => fn ($q) => $q->orderBy('paid_date')->orderBy('id'),
            'payments.partner:id,code,name',
            'payments.collectionReceipt:id,receipt_no,tax_withheld,bir_2307_received,cheque_bank,cheque_date',
            'payments.bankAccount:id,code,name',
            'journalEntry:id,entry_no,status',
        ]);

        return Inertia::render('billing/invoices/show/page', [
            'invoice' => $invoice,
            'openDeposits' => CustomerDeposit::query()
                ->where('partner_id', $invoice->partner_id)
                ->where('status', 'open')
                ->orderBy('deposit_date')
                ->get(['id', 'deposit_date', 'amount', 'applied_amount', 'reference', 'payment_method']),
            'bankAccounts' => $this->bankAccounts(),
            'paymentMethods' => CashMovementService::METHODS,
        ]);
    }

    public function confirm(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->invoiceService->confirm($invoice, (int) $request->user()->id);

        return redirect()->back()->with('status', 'Invoice '.$invoice->invoice_no.' confirmed and posted to receivables.');
    }

    public function collect(Request $request, Invoice $invoice): RedirectResponse
    {
        $payment = $request->validate([
            'paid_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'tax_withheld' => ['nullable', 'numeric', 'min:0'],
            'bir_2307_received' => ['nullable', 'boolean'],
            'invoice_receivable_id' => ['nullable', 'integer', 'exists:invoice_receivables,id'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'payment_method' => ['required', 'string', Rule::in(CashMovementService::LEGACY_METHODS)],
            'reference' => [Rule::requiredIf(in_array($request->input('payment_method'), ['cheque', 'check', 'pdc', 'gcash', 'card', 'bank_transfer'], true)), 'nullable', 'string', 'max:120'],
            'cheque_bank' => ['nullable', 'string', 'max:120'],
            'cheque_date' => ['nullable', 'date'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
        ], [
            'reference.required' => 'Enter the cheque, GCash, card approval or transfer reference number.',
        ]);

        $this->invoiceService->collect($invoice, $payment, (int) $request->user()->id);

        return redirect()->back()->with('status', 'Payment of '.number_format((float) $payment['amount'], 2).' recorded.');
    }

    public function applyDeposit(Request $request, Invoice $invoice): RedirectResponse
    {
        $data = $request->validate([
            'customer_deposit_id' => ['required', 'integer', 'exists:customer_deposits,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'applied_date' => ['required', 'date'],
        ]);

        $deposit = CustomerDeposit::query()->findOrFail($data['customer_deposit_id']);
        $this->invoiceService->applyDeposit($invoice, $deposit, (float) $data['amount'], $data['applied_date'], (int) $request->user()->id);

        return redirect()->back()->with('status', 'Deposit applied to '.$invoice->invoice_no.'.');
    }

    public function destroy(Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->status === 'draft', 422, 'Only draft invoices can be deleted.');

        $invoice->receivables()->delete();
        $invoice->lines()->delete();
        $invoice->delete();

        return redirect()->route('billing.invoices.index')->with('status', 'Draft invoice deleted.');
    }

    protected function bankAccounts()
    {
        return BankAccount::query()->active()->orderBy('code')->get(['id', 'code', 'name', 'bank_name']);
    }

    /**
     * Optical POS order IDs and Job Slip numbers already billed on any non-void invoice across companies,
     * preventing already-invoiced POS orders from reappearing in another company's Ready-to-Bill queue.
     *
     * @return array{0: list<int>, 1: list<string>}
     */
    protected function billedOpticalReferences(): array
    {
        $rows = Invoice::query()
            ->withoutGlobalScope('entity')
            ->where('status', '!=', 'void')
            ->where(function ($q): void {
                $q->whereNotNull('optical_order_id')
                    ->orWhereNotNull('job_slip_no')
                    ->orWhere(fn ($sq) => $sq->where('source_system', 'optical')->whereNotNull('source_id'));
            })
            ->get(['optical_order_id', 'job_slip_no', 'source_system', 'source_id']);

        $ids = [];
        $slips = [];
        foreach ($rows as $row) {
            if ($row->optical_order_id) {
                $ids[] = (int) $row->optical_order_id;
            }
            if ($row->source_system === 'optical' && is_numeric($row->source_id)) {
                $ids[] = (int) $row->source_id;
            }
            if (filled($row->job_slip_no)) {
                $slips[] = trim((string) $row->job_slip_no);
            }
        }

        return [array_values(array_unique($ids)), array_values(array_unique($slips))];
    }

    protected function queueScopeLabel(?string $entityCode, ?string $opticalMap): string
    {
        $wholesaleEntity = (string) config('optical.wholesale_entity', 'JAM_OPTICUS');
        if ($entityCode === $wholesaleEntity || strtolower((string) $opticalMap) === 'wholesale') {
            return 'Wholesale POS orders';
        }

        if ($opticalMap !== null && trim($opticalMap) !== '') {
            return "{$opticalMap} retail POS orders";
        }

        return 'Retail POS orders';
    }

    /**
     * Resolve the owning company for an optical-new order when it is explicitly wholesale or matches a mapped branch.
     *
     * @param  array<string, mixed>  $order
     */
    protected function expectedEntityForOrder(array $order): ?Entity
    {
        if (($order['ownership_version'] ?? 1) == 2) {
            return $this->opticalRouter->collectorFor($order);
        }
        $code = null;
        if (! empty($order['is_wholesale_order'])) {
            $code = (string) config('optical.wholesale_entity', 'JAM_OPTICUS');
        } else {
            $branch = strtolower(trim((string) ($order['branch'] ?? '')));
            $map = (array) config('optical.branch_entities', []);
            if ($branch !== '' && isset($map[$branch])) {
                $code = (string) $map[$branch];
            }
        }

        if ($code === null) {
            return null;
        }

        return Entity::query()->where('code', $code)->first();
    }

    /**
     * Transform a live optical-new order into prefill data for the Sales Invoice form.
     *
     * @param  array<string, mixed>  $order
     * @param  Collection<int, CostCenter>  $costCenters
     * @return array<string, mixed>
     */
    protected function buildPrefillFromOpticalOrder(array $order, $costCenters): array
    {
        $entity = app(EntityContext::class)->current();
        $identity = $this->opticalRouter->resolvePartnerIdentity($order);
        $partner = $entity ? $this->opticalRouter->findExistingPartner($order, $entity) : null;

        // Match branch string (e.g. "A.JAMORA") against active cost centers.
        $branchRaw = strtolower(trim((string) ($order['branch'] ?? '')));
        $branchNorm = preg_replace('/[^a-z0-9]/', '', $branchRaw) ?? '';
        $matchedCostCenter = $costCenters->first(function (CostCenter $cc) use ($branchRaw, $branchNorm): bool {
            if ($branchRaw === '') {
                return false;
            }
            $nameNorm = preg_replace('/[^a-z0-9]/', '', strtolower($cc->name)) ?? '';
            $codeNorm = preg_replace('/[^a-z0-9]/', '', strtolower($cc->code)) ?? '';

            return $nameNorm === $branchNorm
                || $codeNorm === $branchNorm
                || ($branchNorm !== '' && (str_contains($nameNorm, $branchNorm) || str_contains($branchNorm, $nameNorm)));
        }) ?? $costCenters->first();

        $isExempt = $this->opticalRouter->isVatExempt($order);
        $pricedExempt = $isExempt && ($order['pricing_version'] ?? 1) == 2;
        $isSenior = $isExempt && (! $pricedExempt || in_array(strtoupper(trim($order['category'] ?? '')), config('optical.vat_exempt_categories'), true));
        $lines = [];
        foreach ((array) ($order['items'] ?? []) as $item) {
            $isService = ! empty($item['is_service']);
            $label = trim((string) ($item['product_label'] ?? 'Item')) ?: 'Item';
            $lower = strtolower($label);
            $lineType = ! $isService ? 'product' : match (true) {
                str_contains($lower, 'repair') => 'repair',
                str_contains($lower, 'edging') => 'edging',
                str_contains($lower, 'exam') || str_contains($lower, 'consult') || str_contains($lower, 'check') => 'eye_exam',
                default => 'service',
            };

            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $gross = (float) ($item['gross_amount'] ?? $item['amount'] ?? 0);
            $unitPrice = round($gross / $qty, 2);
            $lineDiscount = round((float) ($item['discount_amount'] ?? 0), 2);
            if (($order['pricing_version'] ?? 1) == 2) {
                $lineDiscount = round($gross - $item['pricing_cents']['payable'] / 100, 2);
            }
            $stockType = (string) ($item['stock_type'] ?? '');
            $productCode = trim((string) ($item['product_code'] ?? ''));

            $opticalItemRef = $isService && ! empty($item['products_id'])
                ? 'opt:service:'.(int) $item['products_id']
                : ($stockType !== '' && ($productCode !== '' || ! empty($item['products_id'])) ? "opt:{$stockType}:".($productCode ?: $item['products_id']) : null);

            $discountType = 'none';
            $discountAmount = '0.00';
            $discountReason = '';
            if ($pricedExempt) {
                $discountType = $isSenior ? 'senior_pwd' : 'regular';
                $discountReason = 'VAT-exempt POS discount ('.$order['category'].')';
                $discountAmount = number_format(($item['pricing_cents']['category'] + $item['pricing_cents']['type'] + $item['pricing_cents']['doctor']) / 100, 2, '.', '');
            } elseif ($isSenior) {
                $discountType = 'senior_pwd';
                $discountReason = strtoupper(trim($order['category'] ?? '')) === 'PWD' ? 'PWD' : '';
            } elseif ($lineDiscount > 0) {
                $discountType = 'regular';
                $discountAmount = number_format($lineDiscount, 2, '.', '');
                $discountReason = trim((string) ($order['category'] ?? '')) !== ''
                    ? 'POS discount ('.$order['category'].')'
                    : 'POS order discount';
            }

            $lines[] = [
                'line_type' => $lineType,
                'transfer_line' => $item['line_uuid'] ?? null,
                'inventory_item_id' => $opticalItemRef ?? '',
                'optical_item_ref' => $opticalItemRef,
                'description' => $label,
                'quantity' => (string) $qty,
                'unit_price' => number_format($unitPrice, 2, '.', ''),
                'discount_type' => $discountType,
                'pricing_cents' => ($order['pricing_version'] ?? 1) == 2 ? $item['pricing_cents'] : null,
                'pos_exempt' => $pricedExempt ? $item['pricing_cents'] : null,
                'discount_mode' => 'amount',
                'discount_rate' => '',
                'discount_amount' => $discountAmount,
                'discount_reason' => $discountReason,
                'unit_cost' => number_format(($order['ownership_version'] ?? 1) == 2 ? ($isService ? 0 : $unitPrice) : (float) ($item['unit_cost'] ?? 0), 2, '.', ''),
                'notes' => '',
            ];
        }

        $releaseDate = $this->opticalRouter->businessDate($order['delivered_at'] ?? null)
            ?? Carbon::now('Asia/Manila')->toDateString();

        $walkinNote = empty($order['patient_id']) && ! empty($order['walkin_name'])
            ? 'Walk-in patient: '.$order['walkin_name']
            : '';

        $paymentTypeRaw = strtolower(trim((string) ($order['payment_type'] ?? '')));
        $mappedPaymentMethod = match ($paymentTypeRaw) {
            'card' => 'card',
            'e_wallet', 'gcash' => 'gcash',
            'cheque', 'check' => 'cheque',
            'bank_transfer' => 'bank_transfer',
            default => 'cash',
        };

        return [
            'id' => (int) $order['id'],
            'ts_no' => (string) ($order['ts_no'] ?? ''),
            'branch' => (string) ($order['branch'] ?? ''),
            'customer_name' => (string) ($order['customer_name'] ?? 'Walk-in'),
            'is_wholesale_order' => (bool) ($order['is_wholesale_order'] ?? false),
            'payable_total' => (string) ($order['payable_total'] ?? '0.00'),
            'amount_paid' => (string) ($order['amount_paid'] ?? '0.00'),
            'payment_status' => (string) ($order['payment_status'] ?? 'unpaid'),
            'payment_method' => $mappedPaymentMethod,
            'issued_si' => $entity ? trim((string) $this->opticalRouter->salesInvoiceNo([...$order, 'or' => null], $entity)) : '',
            'category' => $order['category'] ?? null,
            'is_senior_pwd' => $isSenior,
            'partner_id' => $partner?->id,
            'partner_name' => $partner?->name ?? $identity['name'],
            'optical_customer' => $identity,
            'cost_center_id' => $matchedCostCenter?->id,
            'invoice_date' => $releaseDate,
            'notes' => $walkinNote,
            'lines' => $lines,
        ];
    }
}
