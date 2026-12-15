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
            border: 1.5px solid #000;
        }
        th, td {
            border: 1px solid #000;
            padding: 2.5px 3px;
            vertical-align: middle;
            word-wrap: break-word;
            background: #fff;
        }
        th {
            background: #fff;
            font-weight: 700;
            text-align: center;
            font-size: 7px;
            line-height: 1.15;
        }
        thead tr:last-child th {
            border-bottom: 1.5px solid #000;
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
            background: #fff;
            font-weight: 700;
            text-align: left;
            padding: 4px 5px;
            font-size: 8.5px;
        }
        tr.subtotal td {
            background: #fff;
            border-top: 1.5px solid #000;
            border-bottom: 1.5px solid #000;
        }
        tr.grand-total td {
            background: #fff;
            border-top: 1.5px solid #000;
            border-bottom: 1.5px solid #000;
        }
        .emp-row { height: 24px; }
        .signatory-wrap {
            display: flex;
            justify-content: flex-end;
            margin-top: 32px;
            font-size: 9.5px;
        }
        .signatory {
            text-align: center;
            min-width: 190px;
        }
        .signatory .line {
            border-bottom: 1px solid #000;
            padding-bottom: 2px;
            margin-bottom: 3px;
            font-weight: 600;
            min-height: 22px;
        }
        .footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 36px;
            font-size: 9px;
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
                <th colspan="29" style="font-size: 9px; padding: 4px;">PAYROLL SHEET</th>
            </tr>
            <tr>
                <th colspan="2">EMPLOYEES</th>
                <th rowspan="2">BASIC SALARY</th>
                <th rowspan="2">MONTHLY DE MINIMIS BENEFITS</th>
                <th rowspan="2">TOTAL MONTHLY SALARY</th>
                <th>BASIC SALARY</th>
                <th rowspan="2">BASIC/ DAY</th>
                <th>BASIC/ HR</th>
                <th>DE MINIMIS BENEFITS</th>
                <th rowspan="2">ALLOWANCE BONUS COMMISSION REIMBURSABLE</th>
                <th rowspan="2">Daily Allowance</th>
                <th rowspan="2">OT AMOUNT</th>
                <th rowspan="2">TOTAL SALARY</th>
                <th colspan="13">SALARY DEDUCTIONS</th>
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
                <th>Absent late Deduction</th>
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
                    <td colspan="29">Department: {{ $group['department'] }}</td>
                </tr>
                @foreach ($group['rows'] as $row)
                    <tr class="emp-row">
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
                        <td class="num bold">{{ number_format($row['daily_allowance'], 2) }}</td>
                        <td class="num">{{ number_format($row['ot_amount'], 2) }}</td>
                        <td class="num bold">{{ number_format($row['total_salary'], 2) }}</td>
                        <td class="num">{{ number_format($row['absent'], 2) }}</td>
                        <td class="num">{{ number_format($row['late'], 2) }}</td>
                        <td class="num">{{ number_format($row['absent_late_deduction'], 2) }}</td>
                        <td class="num bold">{{ number_format($row['tax'], 2) }}</td>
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
                        <td class="num">{{ $row['adj_less'] > 0 ? '-'.number_format($row['adj_less'], 2) : '0.00' }}</td>
                        <td class="num bold">{{ number_format($row['net_pay'], 2) }}</td>
                    </tr>
                @endforeach
                <tr class="subtotal">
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
                    <td class="num">{{ number_format($group['subtotal']['absent_late_deduction'], 2) }}</td>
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
                    <td class="num">{{ $group['subtotal']['adj_less'] > 0 ? '-'.number_format($group['subtotal']['adj_less'], 2) : '0.00' }}</td>
                    <td class="num">{{ number_format($group['subtotal']['net_pay'], 2) }}</td>
                </tr>
            @endforeach

            <tr class="grand-total">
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
                <td class="num">{{ number_format($grandTotal['absent_late_deduction'], 2) }}</td>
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
                <td class="num">{{ $grandTotal['adj_less'] > 0 ? '-'.number_format($grandTotal['adj_less'], 2) : '0.00' }}</td>
                <td class="num">{{ number_format($grandTotal['net_pay'], 2) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="signatory-wrap">
        <div class="signatory">
            <div class="line">{{ $approverName }}</div>
            <div>Approved/Reviewed by:</div>
        </div>
    </div>

    <div class="footer">
        <div>{{ $printedAt }}</div>
        <div>1</div>
    </div>
</body>
</html>
