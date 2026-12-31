import Heading from '@/components/heading';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { formatPhpCurrency } from '@/lib/currency';
import { hasPermission } from '@/lib/permissions';
import { toast } from '@/lib/toast';
import type { Auth, BreadcrumbItem } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import * as React from 'react';
import { type ReportBranchOption, ReportToolbar } from '../components/report-toolbar';
import { buildExportUrl, getCsrfToken, type ReportPeriodOption } from '../components/report-utils';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Income Statement', href: '/reports/income-statement' }];

type StatementLine = {
    account_code: string;
    account_name: string;
    amount: number;
};

type IncomeStatementData = {
    sections: Record<string, StatementLine[]>;
    section_totals: Record<string, number>;
    gross_profit: number;
    operating_income: number;
    revenue: StatementLine[];
    expenses: StatementLine[];
    total_revenue: number;
    total_expenses: number;
    net_income: number;
};

type Props = {
    periods: ReportPeriodOption[];
    costCenters?: ReportBranchOption[];
};

function SectionTable({ title, lines, totalLabel, total }: { title: string; lines: StatementLine[]; totalLabel: string; total: number }) {
    return (
        <div className="space-y-2">
            <h3 className="text-muted-foreground text-sm font-semibold tracking-wide uppercase">{title}</h3>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>Code</TableHead>
                        <TableHead>Account</TableHead>
                        <TableHead className="text-right">Amount</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {lines.length > 0 ? (
                        lines.map((line) => (
                            <TableRow key={`${title}-${line.account_code}`}>
                                <TableCell className="font-mono text-sm">{line.account_code}</TableCell>
                                <TableCell>{line.account_name}</TableCell>
                                <TableCell className="text-right font-mono tabular-nums">{formatPhpCurrency(line.amount)}</TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={3} className="text-muted-foreground text-center">
                                No {title.toLowerCase()} accounts with activity.
                            </TableCell>
                        </TableRow>
                    )}
                    <TableRow className="bg-muted/40 font-bold">
                        <TableCell colSpan={2}>{totalLabel}</TableCell>
                        <TableCell className="text-right font-mono tabular-nums">{formatPhpCurrency(total)}</TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        </div>
    );
}

export default function IncomeStatementPage({ periods, costCenters = [] }: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const canExport = hasPermission(auth, 'reports.export');

    const [periodId, setPeriodId] = React.useState(periods[0] ? String(periods[0].id) : '');
    const [branchId, setBranchId] = React.useState('all');
    const [data, setData] = React.useState<IncomeStatementData | null>(null);
    const [loading, setLoading] = React.useState(false);
    const [loaded, setLoaded] = React.useState(false);

    const generate = React.useCallback(async () => {
        if (!periodId) {
            toast.error('Please select an accounting period.');
            return;
        }

        setLoading(true);
        setLoaded(false);

        try {
            const res = await fetch('/reports/income-statement/data', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify({
                    period_id: Number(periodId),
                    cost_center_id: branchId !== 'all' ? Number(branchId) : null,
                }),
                credentials: 'same-origin',
            });

            if (!res.ok) throw new Error('Failed to load income statement');

            const json = (await res.json()) as IncomeStatementData;
            setData(json);
            setLoaded(true);
        } catch {
            toast.error('Failed to load income statement. Please try again.');
        } finally {
            setLoading(false);
        }
    }, [periodId, branchId]);

    const exportUrl = buildExportUrl('/reports/income-statement/export', {
        period_id: periodId ? Number(periodId) : undefined,
        cost_center_id: branchId !== 'all' ? Number(branchId) : undefined,
    });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Income Statement" />
            <div className="report-print-area flex h-full flex-1 flex-col gap-5 rounded-xl p-4">
                <Heading title="Income Statement" description="Revenue, expenses, and net income for the selected period." />

                <ReportToolbar
                    periods={periods}
                    periodId={periodId}
                    onPeriodChange={setPeriodId}
                    costCenters={costCenters}
                    branchId={branchId}
                    onBranchChange={setBranchId}
                    onGenerate={generate}
                    loading={loading}
                    canExport={canExport && loaded}
                    exportUrl={exportUrl}
                />

                <Card className="border-border/60 shadow-sm">
                    <CardHeader className="border-border/60 bg-muted/30 border-b py-5">
                        <CardTitle className="text-base font-semibold">Income Statement</CardTitle>
                        <CardDescription>
                            {loaded && data ? `Net income: ${formatPhpCurrency(data.net_income)}` : 'Generate the report to view results.'}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-8 p-4">
                        {loaded && data ? (
                            <>
                                {Object.entries(data.sections).map(([title, lines]) => (
                                    <div key={title} className="space-y-3">
                                        <SectionTable
                                            title={title}
                                            lines={lines}
                                            totalLabel={'Total ' + title.toLowerCase()}
                                            total={data.section_totals[title]}
                                        />
                                        {title === 'Cost of goods sold' && (
                                            <div className="flex justify-between font-semibold">
                                                <span>Gross profit</span>
                                                <span>{formatPhpCurrency(data.gross_profit)}</span>
                                            </div>
                                        )}
                                        {title === 'Operating expenses' && (
                                            <div className="flex justify-between font-semibold">
                                                <span>Net operating income</span>
                                                <span>{formatPhpCurrency(data.operating_income)}</span>
                                            </div>
                                        )}
                                    </div>
                                ))}
                                <div className="flex justify-end border-t pt-4">
                                    <div className="text-right">
                                        <p className="text-muted-foreground text-sm">Net Income</p>
                                        <p className="font-mono text-xl font-bold tabular-nums">{formatPhpCurrency(data.net_income)}</p>
                                    </div>
                                </div>
                            </>
                        ) : (
                            <p className="text-muted-foreground py-8 text-center">Select a period and click Generate.</p>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
