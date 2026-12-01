<?php

namespace App\Http\Controllers\Reports;

use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\CostCenter;
use App\Models\Partner;
use App\Services\Reports\OperationalReportService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Operational & tax reports (Section 9 of the JAM Accounting System specification), per company and per branch.
 */
class OperationalReportsController extends Controller
{
    public function __construct(protected OperationalReportService $reports) {}

    public function show(Request $request, string $report): Response
    {
        $this->authorizeReport($request, $report);

        return Inertia::render('reports/operations/page', [
            'report' => $this->reports->build($report, $this->filters($request)),
            'costCenters' => CostCenter::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'partners' => Partner::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'type']),
            'bankAccounts' => BankAccount::query()->active()->orderBy('code')->get(['id', 'code', 'name', 'bank_name']),
            'reports' => collect(OperationalReportService::REPORTS)
                ->filter(fn (array $r) => $request->user()->can($r['permission']))
                ->map(fn (array $r, string $key) => ['key' => $key, 'title' => $r['title']])
                ->values(),
        ]);
    }

    public function export(Request $request, string $report): BinaryFileResponse
    {
        $this->authorizeReport($request, $report);
        abort_unless($request->user()->can('reports.export') || $request->user()->can(OperationalReportService::REPORTS[$report]['permission']), 403);

        $data = $this->reports->build($report, $this->filters($request));
        $columns = $data['columns'];
        $rows = collect([...$data['rows'], ...($data['totals'] ? [$data['totals']] : [])])
            ->map(fn (array $row) => array_map(fn (array $c) => $row[$c['key']] ?? null, $columns))
            ->all();

        $period = $data['mode'] === 'as_of' ? 'As of '.$data['filters']['as_of'] : $data['filters']['date_from'].' to '.$data['filters']['date_to'];

        return Excel::download(
            new ArrayExport(array_column($columns, 'label'), $rows, [$data['title'], (string) $data['entity'], $period], $data['title']),
            str($data['title'])->slug().'-'.now('Asia/Manila')->format('Ymd').'.xlsx'
        );
    }

    protected function authorizeReport(Request $request, string $report): void
    {
        $definition = OperationalReportService::REPORTS[$report] ?? abort(404);
        abort_unless($request->user()->can($definition['permission']), 403);
    }

    /**
     * @return array{date_from: string|null, date_to: string|null, as_of: string|null, cost_center_id: int|null, partner_id: int|null}
     */
    protected function filters(Request $request): array
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'as_of' => ['nullable', 'date'],
            'cost_center_id' => ['nullable', 'integer'],
            'partner_id' => ['nullable', 'integer'],
            'bank_account_id' => ['nullable', 'integer'],
        ]);

        return [
            'date_from' => $data['date_from'] ?? null,
            'date_to' => $data['date_to'] ?? null,
            'as_of' => $data['as_of'] ?? null,
            'cost_center_id' => isset($data['cost_center_id']) ? (int) $data['cost_center_id'] : null,
            'partner_id' => isset($data['partner_id']) ? (int) $data['partner_id'] : null,
            'bank_account_id' => isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
        ];
    }
}
