<?php

namespace App\Http\Controllers\Reports;

use App\Exports\BalanceSheetExport;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Reports\Concerns\ProvidesPeriodOptions;
use App\Services\Accounting\FinancialStatementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BalanceSheetController extends Controller
{
    use ProvidesPeriodOptions;

    public function __construct(
        private readonly FinancialStatementService $financialStatementService
    ) {}

    public function index(): Response
    {
        return Inertia::render('reports/balance-sheet/page', [
            'periods' => $this->periodOptions(),
            'costCenters' => $this->branchOptions(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period_id' => ['required', 'integer', 'exists:accounting_periods,id'],
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
        ]);

        $branchId = isset($validated['cost_center_id']) ? (int) $validated['cost_center_id'] : null;
        $statement = $this->financialStatementService->balanceSheet((int) $validated['period_id'], $branchId);

        return response()->json($statement);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $validated = $request->validate([
            'period_id' => ['required', 'integer', 'exists:accounting_periods,id'],
            'cost_center_id' => ['nullable', 'integer', 'exists:cost_centers,id'],
        ]);

        $branchId = isset($validated['cost_center_id']) ? (int) $validated['cost_center_id'] : null;
        $statement = $this->financialStatementService->balanceSheet((int) $validated['period_id'], $branchId);

        return Excel::download(
            new BalanceSheetExport($statement),
            'balance-sheet.xlsx'
        );
    }
}
