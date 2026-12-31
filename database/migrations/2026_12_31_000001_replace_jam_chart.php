<?php

use App\Models\Entity;
use App\Support\ChartOfAccounts;
use App\Support\WorkbookChart;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const DEFAULT_NAMES = [
        '1000' => 'Cash on Hand',
        '1016' => 'Post-Dated Cheques on Hand',
        '1020' => 'Card Clearing',
        '1030' => 'GCash / E-Wallet Clearing',
        '1150' => 'Advances to Employees',
        '1200' => 'Inventory',
        '1300' => 'Input VAT',
        '1310' => 'Creditable Withholding Tax (BIR 2307)',
        '1400' => 'Due from Related Entities',
        '1500' => 'Property and Equipment',
        '1510' => 'Accumulated Depreciation',
        '2200' => 'Accrued Expenses',
        '2210' => 'Goods Received Not Billed',
        '2300' => 'Customer Deposits',
        '2400' => 'SSS Payable',
        '2405' => 'SSS Loans Payable',
        '2410' => 'PhilHealth Payable',
        '2420' => 'Pag-IBIG Payable',
        '2425' => 'Pag-IBIG Loans Payable',
        '2430' => 'Withholding Tax Payable',
        '2435' => 'Expanded Withholding Tax Payable',
        '2440' => 'Other Payroll Deductions Payable',
        '2450' => 'Employee Benefits Payable',
        '2500' => 'Salaries Payable',
        '2600' => 'Due to Related Entities',
        '3100' => 'Retained Earnings',
        '3900' => 'Opening Balance Equity',
        '4010' => 'Service Revenue',
        '4020' => 'Sales Revenue – VAT-Exempt',
        '4100' => 'Sales Discounts',
        '4110' => 'Senior Citizen / PWD Discounts',
        '5010' => 'Inventory Losses and Write-offs',
        '6000' => 'Salaries and Wages',
        '6010' => 'Employer Statutory Contributions',
        '6020' => 'Employee Benefits Expense',
        '6100' => 'Rent Expense',
        '6200' => 'Utilities Expense',
        '6300' => 'Office Supplies',
        '6400' => 'Miscellaneous Expense',
        '6450' => 'Cash Short / Over',
        '6500' => 'Depreciation Expense',
        '6600' => 'Bank and Merchant Fees',
    ];

    public function up(): void
    {
        DB::transaction(function () {
            $legacy = [
                '1000' => '1002',
                '1016' => '1022',
                '1020' => '1021',
                '1030' => '1020',
                '1150' => '1110',
                '1200' => '1209',
                '1300' => '1310',
                '1310' => '1320',
                '1400' => '1120',
                '1500' => '1590',
                '1510' => '1591',
                '2200' => '2010',
                '2210' => '2011',
                '2300' => '2110',
                '2400' => '2210',
                '2405' => '2213',
                '2410' => '2211',
                '2420' => '2212',
                '2425' => '2214',
                '2430' => '2200',
                '2435' => '2201',
                '2440' => '2215',
                '2450' => '2223',
                '2500' => '2220',
                '2600' => '2230',
                '3100' => '3200',
                '3900' => '3300',
                '4010' => '4190',
                '4020' => '4090',
                '4100' => '4302',
                '4110' => '4300',
                '5010' => '5040',
                '6000' => '5200',
                '6010' => '5208',
                '6020' => '5209',
                '6100' => '5300',
                '6200' => '5304',
                '6300' => '5320',
                '6400' => '5430',
                '6450' => '5490',
                '6500' => '5390',
                '6600' => '5381',
            ];
            foreach (Entity::all() as $entity) {
                $query = DB::table('accounts')->where('entity_id', $entity->id);
                $accounts = (clone $query)->lockForUpdate()->get()->keyBy('code');
                if (isset($accounts['1002'], $accounts['4302']) && ! isset($accounts['1000'])) {
                    continue;
                }
                $map = $legacy;
                $originalTypes = DB::table('account_types')->pluck('classification', 'id');
                // The old parent bank ledger cannot double as AL Jamora's dedicated bank.
                if (isset($accounts['1010'])) {
                    $map['1010'] = '1090';
                }
                $links = DB::table('bank_account_entity as x')->join('bank_accounts as b', 'b.id', '=', 'x.bank_account_id')
                    ->where('x.entity_id', $entity->id)->pluck('x.gl_account_id', 'b.code');
                foreach (['BANK1' => '1011', 'BANK2' => '1012', 'BANK3' => '1013', 'BANK4' => '1014', 'BANK5' => '1010'] as $bank => $target) {
                    if ($id = $links[$bank] ?? null) {
                        $old = $accounts->firstWhere('id', $id);
                        if (! $old || $old->deleted_at) {
                            throw new RuntimeException("Review {$entity->code} bank link {$bank}.");
                        }
                        $map[$old->code] = $target;
                    }
                }
                $types = ChartOfAccounts::accountTypes();
                $targets = collect(WorkbookChart::definitions($entity->code))->keyBy('code');
                foreach ($accounts as $account) {
                    $code = $account->code;
                    if (isset($map[$code])) {
                        $target = $map[$code];
                        if ($account->deleted_at || (isset($targets[$target]) && $originalTypes[$account->account_type_id] !== $types[$targets[$target]['type']]->classification)) {
                            throw new RuntimeException("Review archived or reclassified account {$entity->code} {$code} before conversion.");
                        }
                        (clone $query)->where('id', $account->id)->update(['code' => 'JAM-MOVE-'.$account->id]);
                    } elseif (isset($targets[$code]) && ! in_array($code, ['1010', '1011', '1012', '1013', '1014', '1100', '2000', '2100', '3000'], true)) {
                        throw new RuntimeException("Review custom account {$entity->code} {$code} before chart replacement.");
                    }
                }
                foreach ($map as $old => $new) {
                    if ($account = $accounts[$old] ?? null) {
                        $changes = ['code' => $new];
                        if (isset($targets[$new]) && ! str_starts_with($new, '101')) {
                            $changes['account_type_id'] = $types[$targets[$new]['type']]->id;
                            // Preserve customized names. A label on a legacy ledger may identify a specific bank or department.
                            if ($account->name === (self::DEFAULT_NAMES[$old] ?? null)) {
                                $changes['name'] = $targets[$new]['name'];
                            }
                            $changes['cash_flow_section'] = $targets[$new]['cash_flow_section'];
                        }
                        (clone $query)->where('id', $account->id)->update($changes);
                    }
                }
                if (isset($accounts['1010']) && $map['1010'] === '1090') {
                    (clone $query)->where('code', '1090')->update(['is_postable' => false]);
                }
                ChartOfAccounts::ensureFor($entity);
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the pre-cutover backup. New journals may reference the replacement chart.');
    }
};
