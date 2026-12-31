<?php

use App\Models\Account;
use App\Models\Entity;
use App\Services\Accounting\FinancialStatementService;
use App\Services\Accounting\TrialBalanceService;
use App\Support\ChartOfAccounts;
use App\Support\WorkbookChart;

it('replaces conflicting ledger numbers without changing account IDs', function () {
    $entity = Entity::create(['code' => 'JAM_OPTICUS', 'name' => 'JAM', 'is_active' => true]);
    $types = ChartOfAccounts::accountTypes();
    $old = [];
    foreach (['1000' => 'Cash on Hand', '1010' => 'Cash in Bank', '1020' => 'Card Clearing', '1030' => 'GCash', '1300' => 'Input VAT', '1310' => 'Creditable Withholding Tax', '1200' => 'Inventory'] as $code => $name) {
        $old[$code] = Account::create(['entity_id' => $entity->id, 'code' => (string) $code, 'name' => $name, 'account_type_id' => $types['Current Assets']->id]);
    }
    $migration = require database_path('migrations/2026_12_31_000001_replace_jam_chart.php');
    $migration->up();
    $migration->up();
    foreach (['1000' => '1002', '1010' => '1090', '1020' => '1021', '1030' => '1020', '1300' => '1310', '1310' => '1320', '1200' => '1209'] as $code => $expected) {
        expect($old[$code]->fresh()->code)->toBe($expected);
    }
    $rows = WorkbookChart::rows();
    expect($rows)->toHaveCount(127)
        ->and(Account::whereIn('code', array_keys($rows))->count())->toBe(127)
        ->and(Account::where('code', '1010')->first()->is_active)->toBeFalse()
        ->and(Account::where('code', '1011')->first()->is_active)->toBeTrue();
});

it('calculates gross profit and operating income after contra sales', function () {
    $trial = Mockery::mock(TrialBalanceService::class);
    $rows = [];
    foreach (['4010' => -5000, '4301' => 1000, '5010' => 800, '5300' => 300, '4400' => -20, '5500' => 5] as $code => $amount) {
        $rows[] = ['account_code' => (string) $code, 'account_name' => 'Example', 'classification' => $code < 5000 ? 'revenue' : 'expense', 'debit' => max(0, $amount), 'credit' => max(0, -$amount)];
    }
    $trial->shouldReceive('getTrialBalance')->once()->andReturn($rows);
    $report = (new FinancialStatementService($trial))->incomeStatement(1);
    expect($report['gross_profit'])->toBe(3200.0)->and($report['operating_income'])->toBe(2900.0)->and($report['net_income'])->toBe(2915.0);
});

it('rolls back a conflicting custom ledger before reusing any codes', function () {
    $entity = Entity::create(['code' => 'A_JAMORA', 'name' => 'A. Jamora', 'is_active' => true]);
    $type = ChartOfAccounts::accountTypes()['Current Assets'];
    foreach (['1000', '1002'] as $code) {
        Account::create(['entity_id' => $entity->id, 'code' => $code, 'name' => 'Custom '.$code, 'account_type_id' => $type->id]);
    }
    $migration = require database_path('migrations/2026_12_31_000001_replace_jam_chart.php');
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Review custom account');
    expect(Account::orderBy('code')->pluck('code')->all())->toBe(['1000', '1002']);
});
