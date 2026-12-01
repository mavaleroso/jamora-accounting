<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\CostCenter;
use App\Models\DailyClosing;
use App\Services\Accounting\DailyClosingService;
use App\Support\EntityContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Section 5.1 of the JAM Accounting System specification:
 *  - Replaces the handwritten Cashier's Report.
 *  - One numbered closing per branch per day.
 *  - Collections by mode totalled by the system from that day's receipts.
 *  - Cash counted typed by the cashier -> Short / over computed and posted.
 *  - Deposit slip lines -> Dr Bank, Cr Cash on hand or Cheques on hand (with intercompany Due to / Due from when
 *    deposited into another company's bank account).
 */
class DailyClosingsController extends Controller
{
    public function __construct(protected DailyClosingService $closings) {}

    public function index(Request $request, EntityContext $entityContext): Response
    {
        $costCenters = CostCenter::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);
        $today = Carbon::now('Asia/Manila')->toDateString();

        $selectedBranchId = $request->integer('cost_center_id') ?: ($costCenters->first()?->id ?? null);
        $selectedDate = $request->get('closing_date') ?: $today;

        $filters = [
            'cost_center_id' => $request->integer('filter_cost_center_id') ?: null,
            'date_from' => $request->get('date_from'),
            'date_to' => $request->get('date_to'),
        ];

        $closings = DailyClosing::query()
            ->with([
                'costCenter:id,code,name',
                'deposits.bankAccount.entity:id,code,name',
                'preparedByUser:id,name',
                'approvedByUser:id,name',
                'journalEntry:id,entry_no,status',
            ])
            ->when($filters['cost_center_id'], fn ($q, $cc) => $q->where('cost_center_id', $cc))
            ->when($filters['date_from'], fn ($q, $d) => $q->whereDate('closing_date', '>=', $d))
            ->when($filters['date_to'], fn ($q, $d) => $q->whereDate('closing_date', '<=', $d))
            ->orderByDesc('closing_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        // Include all active bank accounts (current company first, then other companies for cross-company deposits per Section 9)
        $currentEntityId = $entityContext->id();
        $bankAccounts = BankAccount::query()
            ->withoutGlobalScope('entity')
            ->with('entity:id,code,name')
            ->where('is_active', true)
            ->orderByRaw('entity_id = ? desc', [(int) $currentEntityId])
            ->orderBy('code')
            ->get()
            ->map(fn (BankAccount $b) => [
                'id' => $b->id,
                'code' => $b->code,
                'name' => $b->name,
                'bank_name' => $b->bank_name,
                'entity_id' => $b->entity_id,
                'entity_name' => $b->entity?->name,
                'is_other_company' => (int) $b->entity_id !== (int) $currentEntityId,
            ])
            ->values();

        return Inertia::render('accounting/daily-closings/page', [
            'closings' => $closings,
            'filters' => $filters,
            'costCenters' => $costCenters,
            'selectedBranchId' => $selectedBranchId,
            'selectedDate' => $selectedDate,
            'daySummary' => $this->closings->summarizeDay($selectedBranchId, $selectedDate),
            'bankAccounts' => $bankAccounts,
            'nextReportNo' => $this->closings->nextReportNo(),
            'entityName' => $entityContext->current()?->name,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'cost_center_id' => ['required', 'integer', 'exists:cost_centers,id'],
            'closing_date' => ['required', 'date'],
            'report_no' => ['nullable', 'string', 'max:100'],
            'cash_counted' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'cheque_receipt_ids' => ['nullable', 'array'],
            'cheque_receipt_ids.*' => ['integer', 'exists:collection_receipts,id'],
            'deposits' => ['nullable', 'array'],
            'deposits.*.deposit_slip_no' => ['required_with:deposits.*.amount', 'nullable', 'string', 'max:100'],
            'deposits.*.source_mode' => ['required_with:deposits.*.amount', 'nullable', 'in:cash,cheque'],
            'deposits.*.bank_account_id' => ['required_with:deposits.*.amount', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'deposits.*.amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $closing = $this->closings->create($data, (int) $request->user()->id);

        return redirect()->back()->with('status', 'Daily closing '.$closing->report_no.' recorded and posted.');
    }

    public function approve(Request $request, DailyClosing $dailyClosing): RedirectResponse
    {
        $this->closings->approve($dailyClosing, (int) $request->user()->id);

        return redirect()->back()->with('status', 'Daily closing '.$dailyClosing->report_no.' approved.');
    }
}
