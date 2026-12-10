<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payroll Sheet — {{ $entityName }} ({{ $periodLabel }})</title>
    <style>
        @page {
            size: landscape;
            margin: 8mm;
        }
        * { box-sizing: border-box; }
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 9px;
            color: #111;
            margin: 0;
            padding: 12px;
            background: #fff;
        }
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 12px;
            margin-bottom: 12px;
            background: #f4f4f5;
            border: 1px solid #d4d4d8;
            border-radius: 6px;
            font-size: 12px;
        }
        .toolbar button, .toolbar a {
            padding: 6px 12px;
            border-radius: 4px;
            border: 1px solid #27272a;
            background: #18181b;
            color: #fff;
            text-decoration: none;
            font-size: 12px;
            cursor: pointer;
        }
        .toolbar a.secondary {
            background: #fff;
            color: #18181b;
            border-color: #a1a1aa;
        }
        @media print {
            body { padding: 0; }
            .toolbar { display: none; }
        }
        .header {
            margin-bottom: 6px;
        }
        .company-name {
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.2px;
        }
        .period-line {
            font-size: 9.5px;
            margin-top: 2px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        th, td {
            border: 1px solid #444;
            padding: 2.5px 3px;
            vertical-align: middle;
            word-wrap: break-word;
        }
        th {
            background: #e5e7eb;
            font-weight: 700;
            text-align: center;
            font-size: 7.5px;
            line-height: 1.15;
        }
        td.num {
            text-align: right;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        td.center { text-align: center; }
        td.bold, tr.subtotal td, tr.grand-total td {
            font-weight: 700;
        }
        tr.dept-header td {
            background: #f3f4f6;
            font-weight: 700;
            text-align: left;
            padding: 4px 5px;
            font-size: 8.5px;
        }
        tr.subtotal td {
            background: #fafafa;
        }
        tr.grand-total td {
            background: #e5e7eb;
            border-top: 2px solid #111;
        }
        .sig-col {
            width: 44px;
            border: none !important;
            background: transparent !important;
        }
        .emp-row { height: 24px; }
        .footer {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 26px;
            font-size: 9.5px;
        }
        .signatory {
            text-align: center;
            min-width: 190px;
        }
        .signatory .line {
            border-bottom: 1px solid #111;
            padding-bottom: 2px;
            margin-bottom: 3px;
            font-weight: 600;
            min-height: 22px;
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <div>
            <strong>{{ $entityName }}</strong> &middot; Payroll Sheet ({{ $run->run_no }}) &middot; {{ $periodLabel }}
        </div>
        <div style="display:flex; gap:8px;">
            <a href="{{ route('payroll.runs.show', $run) }}" class="secondary">Back to Payroll Run</a>
            <button type="button" onclick="window.print()">Print / Save as PDF</button>
        </div>
    </div>

    <div class="header">
        <div class="company-name">{{ $entityName }}</div>
        <div class="period-line">PERIOD COVERED: {{ $periodLabel }}</div>
    </div>

    <table>
        <thead>
            <tr>
                <th class="sig-col" rowspan="3"></th>
                <th colspan="28" style="font-size: 9px; padding: 4px;">PAYROLL SHEET</th>
            </tr>
            <tr>
                <th colspan="2">EMPLOYEES</th>
                <th rowspan="2">BASIC SALARY</th>
                <th rowspan="2">MONTHLY DE MINIMIS</th>
                <th rowspan="2">TOTAL MONTHLY</th>
                <th>BASIC SALARY</th>
                <th rowspan="2">BASIC/ DAY</th>
                <th>BASIC/ HR</th>
                <th>DE MINIMIS</th>
                <th rowspan="2">ALLOW / BONUS / COMM</th>
                <th rowspan="2">DAILY ALLOW</th>
                <th rowspan="2">OT AMOUNT</th>
                <th rowspan="2">TOTAL SALARY</th>
                <th colspan="12">SALARY DEDUCTIONS</th>
                <th colspan="2">ADJUSTMENTS</th>
                <th rowspan="2">NET PAY</th>
            </tr>
            <tr>
                <th style="width: 24px;">ID</th>
                <th style="width: 102px;">Full Name</th>
                <th>{{ $periodsPerMonth }}</th>
                <th>{{ $hoursPerDay }}</th>
                <th>{{ $periodsPerMonth }}</th>
                <th>ABSENT</th>
                <th>LATE</th>
                <th>TAX</th>
                <th>SSS</th>
                <th>MPF</th>
                <th>PHEE</th>
                <th>HDMF</th>
                <th>LOANS</th>
                <th>SSS/CAL LOAN</th>
                <th>HDMF/CAL LOAN</th>
                <th>EXT LOAN</th>
                <th>TOTAL</th>
                <th>ADD</th>
                <th>LESS</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($groups as $group)
                <tr class="dept-header">
                    <td class="sig-col"></td>
                    <td colspan="28">Department: {{ $group['department'] }}</td>
                </tr>
                @foreach ($group['rows'] as $row)
                    <tr class="emp-row">
                        <td class="sig-col"></td>
                        <td class="center">{{ $row['employee_code'] }}</td>
                        <td>{{ $row['full_name'] }}</td>
                        <td class="num">{{ number_format($row['monthly_basic'], 2) }}</td>
                        <td class="num">{{ number_format($row['monthly_de_minimis'], 2) }}</td>
                        <td class="num">{{ number_format($row['total_monthly'], 2) }}</td>
                        <td class="num bold">{{ number_format($row['period_basic'], 2) }}</td>
                        <td class="num">{{ number_format($row['daily_rate'], 2) }}</td>
                        <td class="num">{{ number_format($row['hourly_rate'], 2) }}</td>
                        <td class="num">{{ number_format($row['period_de_minimis'], 2) }}</td>
                        <td class="num">{{ number_format($row['allow_bonus'], 2) }}</td>
                        <td class="num">{{ number_format($row['daily_allowance'], 2) }}</td>
                        <td class="num">{{ number_format($row['ot_amount'], 2) }}</td>
                        <td class="num bold">{{ number_format($row['total_salary'], 2) }}</td>
                        <td class="num">{{ number_format($row['absent'], 2) }}</td>
                        <td class="num">{{ number_format($row['late'], 2) }}</td>
                        <td class="num">{{ number_format($row['tax'], 2) }}</td>
                        <td class="num">{{ number_format($row['sss'], 2) }}</td>
                        <td class="num">{{ number_format($row['mpf'], 2) }}</td>
                        <td class="num">{{ number_format($row['phee'], 2) }}</td>
                        <td class="num">{{ number_format($row['hdmf'], 2) }}</td>
                        <td class="num">{{ number_format($row['loans'], 2) }}</td>
                        <td class="num">{{ number_format($row['sss_loan'], 2) }}</td>
                        <td class="num">{{ number_format($row['hdmf_loan'], 2) }}</td>
                        <td class="num">{{ number_format($row['ext_loan'], 2) }}</td>
                        <td class="num bold">{{ number_format($row['total_deductions'], 2) }}</td>
                        <td class="num">{{ number_format($row['adj_add'], 2) }}</td>
                        <td class="num">{{ number_format($row['adj_less'], 2) }}</td>
                        <td class="num bold">{{ number_format($row['net_pay'], 2) }}</td>
                    </tr>
                @endforeach
                <tr class="subtotal">
                    <td class="sig-col"></td>
                    <td colspan="2">Sub Total</td>
                    <td class="num">{{ number_format($group['subtotal']['monthly_basic'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['monthly_de_minimis'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['total_monthly'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['period_basic'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['daily_rate'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['hourly_rate'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['period_de_minimis'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['allow_bonus'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['daily_allowance'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['ot_amount'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['total_salary'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['absent'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['late'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['tax'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['sss'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['mpf'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['phee'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['hdmf'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['loans'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['sss_loan'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['hdmf_loan'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['ext_loan'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['total_deductions'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['adj_add'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['adj_less'], 2) }}</td>
                    <td class="num">{{ number_format($group['subtotal']['net_pay'], 2) }}</td>
                </tr>
            @endforeach

            <tr class="grand-total">
                <td class="sig-col"></td>
                <td colspan="2">Total</td>
                <td class="num">{{ number_format($grandTotal['monthly_basic'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['monthly_de_minimis'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['total_monthly'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['period_basic'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['daily_rate'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['hourly_rate'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['period_de_minimis'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['allow_bonus'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['daily_allowance'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['ot_amount'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['total_salary'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['absent'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['late'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['tax'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['sss'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['mpf'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['phee'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['hdmf'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['loans'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['sss_loan'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['hdmf_loan'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['ext_loan'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['total_deductions'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['adj_add'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['adj_less'], 2) }}</td>
                <td class="num">{{ number_format($grandTotal['net_pay'], 2) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="footer">
        <div>{{ $printedAt }}</div>
        <div class="signatory">
            <div class="line">{{ $approverName }}</div>
            <div>Approved/Reviewed by:</div>
        </div>
    </div>
</body>
</html>
