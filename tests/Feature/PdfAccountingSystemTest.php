<?php

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\CollectionReceipt;
use App\Models\CostCenter;
use App\Models\Entity;
use App\Models\Invoice;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Partner;
use App\Models\User;
use App\Services\Accounting\DailyClosingService;
use App\Services\Accounting\FinancialStatementService;
use App\Services\Billing\CollectionReceiptService;
use App\Services\Billing\InvoiceService;
use App\Services\Optical\OpticalSource;
use App\Services\Optical\OpticalSyncService;
use App\Services\Reports\AgingReportService;
use App\Services\Reports\OperationalReportService;
use App\Support\ChartOfAccounts;
use App\Support\EntityContext;
use Database\Seeders\AccountingSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\Support\FakeOpticalSource;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Source documents post right away in these worked-example tests so we inspect the posted ledger entries directly.
    config(['accounting.approve_source_documents' => false, 'accounting.auto_post_source_documents' => true]);

    $this->entity = Entity::create(['code' => 'JAM_OPTICUS', 'name' => 'JAM Opticus', 'is_active' => true]);
    $this->clinicEntity = Entity::create(['code' => 'A_JAMORA', 'name' => 'A. Jamora Optical', 'is_active' => true]);
    $this->seed(AccountingSetupSeeder::class);
    app(EntityContext::class)->set($this->entity);

    $permissions = [
        'billing.view', 'billing.manage', 'billing.collect',
        'banks.view', 'banks.manage', 'banks.reconcile',
        'accounts.view', 'accounts.manage',
        'journals.view', 'journals.create', 'journals.update', 'journals.post', 'journals.approve',
        'reports.daily-sales.view', 'reports.vat-summary.view', 'reports.ar-aging.view', 'reports.income-statement.view', 'reports.export',
    ];
    foreach ($permissions as $p) {
        Permission::findOrCreate($p, 'web');
    }

    $this->user = User::factory()->create();
    $this->user->givePermissionTo($permissions);
    $this->user->entities()->attach([$this->entity->id => ['is_default' => true], $this->clinicEntity->id => ['is_default' => false]]);

    $this->branch = CostCenter::where('code', 'MAIN')->firstOrFail();
    $this->smBranch = CostCenter::where('code', 'SM')->firstOrFail();

    $this->bank = BankAccount::create([
        'entity_id' => $this->entity->id,
        'code' => 'BDO-JAM',
        'name' => 'BDO Operating',
        'bank_name' => 'BDO',
        'is_active' => true,
    ]);
    ChartOfAccounts::ensureBankLedger($this->bank);
    $this->bank->refresh();

    $this->patient = Partner::create([
        'entity_id' => $this->entity->id,
        'code' => 'P-001',
        'name' => 'Juan dela Cruz',
        'type' => 'patient',
        'is_active' => true,
    ]);

    $this->philhealth = Partner::create([
        'entity_id' => $this->entity->id,
        'code' => 'PAY-YAKAP',
        'name' => 'PhilHealth YAKAP',
        'type' => 'customer',
        'tin' => '000-111-222-000',
        'is_active' => true,
    ]);
});

function entryLinesByCode(JournalEntry $entry): array
{
    $entry->loadMissing(['lines' => fn ($q) => $q->with(['account' => fn ($aq) => $aq->withoutGlobalScope('entity')])]);
    $out = [];
    foreach ($entry->lines as $line) {
        $code = $line->account->code;
        $out[$code] ??= ['debit' => 0.0, 'credit' => 0.0];
        $out[$code]['debit'] = round($out[$code]['debit'] + (float) $line->debit, 2);
        $out[$code]['credit'] = round($out[$code]['credit'] + (float) $line->credit, 2);
    }

    return $out;
}

test('PDF Section 3.5 Example A: Regular discount of 10% on ₱5,600 tag price posts exact net sales, discount and VAT', function () {
    $invoice = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-0001',
        'bir_si_or_no' => 'SI-0001',
        'invoice_date' => now()->toDateString(),
        'pricing_type' => 'retail',
        'post_immediately' => true,
        'amount_paid_today' => 5040,
        'payment_method_today' => 'cash',
    ], [
        [
            'line_type' => 'product',
            'description' => 'Progressive eyeglasses',
            'quantity' => 1,
            'unit_price' => 5600,
            'discount_type' => 'regular',
            'discount_rate' => 10,
            'discount_reason' => 'Promo 10% discount',
        ],
    ], $this->user->id);

    // Price after discount: 5,600 - 560 = 5,040; VAT: 5,040 / 1.12 * 12% = 540; Net sales: 4,500
    expect((float) $invoice->total_amount)->toBe(5040.0)
        ->and((float) $invoice->vat_amount)->toBe(540.0)
        ->and((float) $invoice->vatable_sales)->toBe(4500.0)
        ->and((float) $invoice->subtotal)->toBe(5000.0)
        ->and((float) $invoice->regular_discount_total)->toBe(500.0)
        ->and((float) $invoice->amount_paid)->toBe(5040.0)
        ->and((float) $invoice->balance_due)->toBe(0.0)
        ->and($invoice->status)->toBe('paid');

    // Sales Journal entry: Dr AR 5,040, Dr Sales discounts 500, Cr Sales 5,000, Cr Output VAT 540
    $salesEntry = JournalEntry::findOrFail($invoice->journal_entry_id);
    $lines = entryLinesByCode($salesEntry);
    expect($lines['1100']['debit'])->toBe(5040.0)
        ->and($lines['4302']['debit'])->toBe(500.0)
        ->and($lines['4000']['credit'])->toBe(5000.0)
        ->and($lines['2100']['credit'])->toBe(540.0);

    // Collection Receipt entry created on release: Dr Cash on hand 5,040, Cr AR 5,040
    $receipt = CollectionReceipt::firstOrFail();
    $crLines = entryLinesByCode(JournalEntry::findOrFail($receipt->journal_entry_id));
    expect($crLines['1002']['debit'])->toBe(5040.0)
        ->and($crLines['1100']['credit'])->toBe(5040.0);
});

test('PDF Section 3.5 Example B: Senior citizen on ₱5,600 tag price removes VAT then takes 20% off and posts to VAT-exempt sales', function () {
    // Missing Senior ID is rejected when senior_pwd_id_no key is provided empty
    expect(fn () => app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-0002-ERR',
        'invoice_date' => now()->toDateString(),
        'senior_pwd_name' => '',
        'senior_pwd_id_no' => '',
    ], [
        ['line_type' => 'product', 'description' => 'Eyeglasses', 'quantity' => 1, 'unit_price' => 5600, 'discount_type' => 'senior_pwd'],
    ], $this->user->id))->toThrow(ValidationException::class);

    $invoice = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-0002',
        'bir_si_or_no' => 'SI-0002',
        'invoice_date' => now()->toDateString(),
        'senior_pwd_name' => 'Juan dela Cruz',
        'senior_pwd_id_no' => 'OSCA-998877',
        'post_immediately' => true,
        'amount_paid_today' => 4000,
        'payment_method_today' => 'cash',
    ], [
        [
            'line_type' => 'product',
            'description' => 'Eyeglasses',
            'quantity' => 1,
            'unit_price' => 5600,
            'discount_type' => 'senior_pwd',
        ],
    ], $this->user->id);

    // Less VAT: 5,600 / 1.12 = 5,000; Less 20%: 1,000; Customer pays ₱4,000, VAT-exempt
    expect((float) $invoice->total_amount)->toBe(4000.0)
        ->and((float) $invoice->vat_amount)->toBe(0.0)
        ->and((float) $invoice->vat_exempt_sales)->toBe(5000.0)
        ->and((float) $invoice->senior_pwd_discount_total)->toBe(1000.0)
        ->and((float) $invoice->balance_due)->toBe(0.0);

    // Entry: Dr AR 4,000, Dr Senior / PWD discount (4110) 1,000, Cr Sales, VAT-exempt (4020) 5,000
    $salesEntry = JournalEntry::findOrFail($invoice->journal_entry_id);
    $lines = entryLinesByCode($salesEntry);
    expect($lines['1100']['debit'])->toBe(4000.0)
        ->and($lines['4300']['debit'])->toBe(1000.0)
        ->and($lines['4090']['credit'])->toBe(5000.0)
        ->and(isset($lines['2100']))->toBeFalse();
});

test('PDF Section 3.5 Example C & Section 4 YAKAP Collection with BIR 2307 Withholding Tax', function () {
    // 1. Mismatched Patient share + Payer share is blocked (Section 3.4)
    expect(fn () => app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-0003-BAD',
        'invoice_date' => now()->toDateString(),
        'patient_share' => 3000,
        'payers' => [['partner_id' => $this->philhealth->id, 'amount' => 2000]], // 3,000 + 2,000 = 5,000 != 5,600
    ], [
        ['line_type' => 'product', 'description' => 'Eyeglasses', 'quantity' => 1, 'unit_price' => 5600, 'discount_type' => 'none'],
    ], $this->user->id))->toThrow(ValidationException::class);

    // 2. Example C: Total due 5,600 (sales 5,000, VAT 600). Patient pays 3,100 on release; PhilHealth billed 2,500.
    $invoice = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-0003',
        'bir_si_or_no' => 'SI-0003',
        'job_slip_no' => 'JS-101',
        'invoice_date' => now()->toDateString(),
        'patient_share' => 3100,
        'payers' => [['partner_id' => $this->philhealth->id, 'amount' => 2500]],
        'post_immediately' => true,
        'amount_paid_today' => 3100,
        'payment_method_today' => 'cash',
    ], [
        [
            'line_type' => 'product',
            'description' => 'YAKAP package eyeglasses',
            'quantity' => 1,
            'unit_price' => 5600,
            'discount_type' => 'none',
            'unit_cost' => 1800,
        ],
    ], $this->user->id);

    expect((float) $invoice->total_amount)->toBe(5600.0)
        ->and((float) $invoice->amount_paid)->toBe(3100.0)
        ->and((float) $invoice->balance_due)->toBe(2500.0)
        ->and($invoice->status)->toBe('partially_paid');

    // Patient's receivable share is paid (0 balance); PhilHealth's receivable share is open (2,500 balance)
    $patientRec = $invoice->receivables->firstWhere('role', 'patient');
    $payerRec = $invoice->receivables->firstWhere('role', 'payer');
    expect((float) $patientRec->balance_due)->toBe(0.0)
        ->and($patientRec->status)->toBe('paid')
        ->and((float) $payerRec->balance_due)->toBe(2500.0)
        ->and($payerRec->partner_id)->toBe($this->philhealth->id);

    // AR Aging shows PhilHealth YAKAP owing 2,500
    $aging = app(AgingReportService::class)->build('ar', now()->toDateString(), $this->branch->id);
    expect($aging['totals']['total'])->toBe(2500.0)
        ->and($aging['summary'][0]['party_name'])->toBe('PhilHealth YAKAP')
        ->and($aging['summary'][0]['total'])->toBe(2500.0);

    // 3. Section 4 Example (YAKAP payment): PhilHealth pays the ₱2,500. Amount received 2,450 cheque, tax withheld 50.
    // Entry: Dr Cheques on hand (1015) 2,450, Dr Creditable withholding tax (1310) 50, Cr Receivable, PhilHealth (1100) 2,500.
    $yakapReceipt = app(CollectionReceiptService::class)->create([
        'cost_center_id' => $this->branch->id,
        'receipt_no' => 'CR-YAKAP-01',
        'receipt_date' => now()->toDateString(),
        'partner_id' => $this->philhealth->id,
        'payment_method' => 'cheque',
        'amount_received' => 2450,
        'tax_withheld' => 50,
        'bir_2307_received' => true,
        'reference' => 'LBP-CHK-8899',
        'cheque_bank' => 'Landbank',
        'cheque_date' => now()->toDateString(),
        'allocations' => [[
            'invoice_id' => $invoice->id,
            'invoice_receivable_id' => $payerRec->id,
            'amount_applied' => 2500,
        ]],
    ], $this->user->id);

    $crEntry = JournalEntry::findOrFail($yakapReceipt->journal_entry_id);
    $crLines = entryLinesByCode($crEntry);
    expect($crLines['1015']['debit'])->toBe(2450.0)
        ->and($crLines['1320']['debit'])->toBe(50.0)
        ->and($crLines['1100']['credit'])->toBe(2500.0)
        ->and((float) $invoice->fresh()->balance_due)->toBe(0.0)
        ->and($invoice->fresh()->status)->toBe('paid')
        ->and((float) $payerRec->fresh()->balance_due)->toBe(0.0);
});

test('PDF Section 5: PDC maturity, Daily Closing with Cash Short/Over, and Cross-Company Bank Deposit', function () {
    $inv1 = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-0100',
        'invoice_date' => now()->toDateString(),
        'post_immediately' => true,
        'amount_paid_today' => 3000,
        'payment_method_today' => 'cash',
    ], [
        ['line_type' => 'product', 'description' => 'Frames', 'quantity' => 1, 'unit_price' => 3000, 'discount_type' => 'none'],
    ], $this->user->id);

    $inv2 = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->philhealth->id,
        'invoice_no' => 'SI-0101',
        'invoice_date' => now()->toDateString(),
        'post_immediately' => true,
    ], [
        ['line_type' => 'product', 'description' => 'Corporate order', 'quantity' => 1, 'unit_price' => 2000, 'discount_type' => 'none'],
    ], $this->user->id);

    // Receive a Post-Dated Cheque (PDC) for SI-0101 -> hits 1016 Post-Dated Cheques on Hand
    $pdcReceipt = app(CollectionReceiptService::class)->create([
        'cost_center_id' => $this->branch->id,
        'receipt_date' => now()->toDateString(),
        'partner_id' => $this->philhealth->id,
        'payment_method' => 'pdc',
        'amount_received' => 2000,
        'reference' => 'PDC-555',
        'cheque_bank' => 'BPI',
        'cheque_date' => now()->toDateString(),
        'allocations' => [['invoice_id' => $inv2->id, 'amount_applied' => 2000]],
    ], $this->user->id);

    $pdcEntry = entryLinesByCode(JournalEntry::findOrFail($pdcReceipt->journal_entry_id));
    expect($pdcEntry['1022']['debit'])->toBe(2000.0)
        ->and($pdcReceipt->cheque_status)->toBe('on_hand');

    // Mature the PDC -> moves from 1016 Post-Dated Cheques on Hand to 1015 Cheques on Hand
    $matured = app(CollectionReceiptService::class)->maturePdc($pdcReceipt, now()->toDateString(), $this->user->id);
    $matLines = entryLinesByCode(JournalEntry::findOrFail($matured->matured_journal_entry_id));
    expect($matured->cheque_status)->toBe('matured')
        ->and($matLines['1015']['debit'])->toBe(2000.0)
        ->and($matLines['1022']['credit'])->toBe(2000.0);

    // Create a bank account owned by A. Jamora Optical (the second company) to test cross-company deposit (Section 9)
    $clinicBank = BankAccount::withoutGlobalScope('entity')->create([
        'entity_id' => $this->clinicEntity->id,
        'code' => 'MBTC-AJO',
        'name' => 'Metrobank A. Jamora',
        'bank_name' => 'Metrobank',
        'is_active' => true,
    ]);
    ChartOfAccounts::ensureBankLedger($clinicBank, $this->clinicEntity->id);

    // Run Daily Closing for MAIN branch:
    // System cash collected = 3,000; Cashier counts 2,950 (50 shortage).
    // Deposit 1: 2,950 cash into JAM Opticus's own BDO bank.
    // Deposit 2: 2,000 cheque into A. Jamora Optical's Metrobank (cross-company deposit!).
    $closing = app(DailyClosingService::class)->create([
        'cost_center_id' => $this->branch->id,
        'closing_date' => now()->toDateString(),
        'report_no' => 'DC-MAIN-001',
        'cash_counted' => 2950,
        'cheque_receipt_ids' => [$matured->id],
        'deposits' => [
            [
                'deposit_slip_no' => 'SLIP-CASH-01',
                'source_mode' => 'cash',
                'bank_account_id' => $this->bank->id,
                'amount' => 2950,
            ],
            [
                'deposit_slip_no' => 'SLIP-CHQ-02',
                'source_mode' => 'cheque',
                'bank_account_id' => $clinicBank->id,
                'amount' => 2000,
            ],
        ],
    ], $this->user->id);

    expect((float) $closing->cash_collected)->toBe(3000.0)
        ->and((float) $closing->cash_counted)->toBe(2950.0)
        ->and((float) $closing->short_over)->toBe(-50.0)
        ->and($matured->fresh()->cheque_status)->toBe('deposited');

    // Cash shortage entry: Dr 6450 Cash Short / Over 50, Cr 1000 Cash on Hand 50
    $shortEntry = entryLinesByCode(JournalEntry::findOrFail($closing->journal_entry_id));
    expect($shortEntry['5490']['debit'])->toBe(50.0)
        ->and($shortEntry['1002']['credit'])->toBe(50.0);

    // Cross-company deposit entries:
    // In JAM Opticus: Dr 1400 Due from Related Entities 2,000, Cr 1015 Cheques on Hand 2,000
    // In A. Jamora Optical: Dr Bank (1011) 2,000, Cr 2600 Due to Related Entities 2,000
    $crossDeposit = $closing->deposits->firstWhere('deposit_slip_no', 'SLIP-CHQ-02');
    $collectorDepositLines = entryLinesByCode(JournalEntry::withoutGlobalScope('entity')->findOrFail($crossDeposit->journal_entry_id));
    $ownerDepositLines = entryLinesByCode(JournalEntry::withoutGlobalScope('entity')->findOrFail($crossDeposit->intercompany_journal_entry_id));

    expect($collectorDepositLines['1120']['debit'])->toBe(2000.0)
        ->and($collectorDepositLines['1015']['credit'])->toBe(2000.0)
        ->and($ownerDepositLines['1016']['debit'])->toBe(2000.0)
        ->and($ownerDepositLines['2230']['credit'])->toBe(2000.0);
});

test('PDF Section 6, 7, 8 & 9: Journal attachments, Opening balances, Direct DB Job Slip lookup, and all new Reports', function () {
    Storage::fake('local');

    // 1. Direct DB Job Slip lookup via OpticalSource
    $fakeOptical = new FakeOpticalSource;
    $fakeOptical['orders'] = [[
        'id' => 77,
        'ts_no' => 'SLIP-777',
        'customer_name' => 'Juan dela Cruz',
        'branch' => 'Main',
        'items' => [
            ['id' => 1, 'product_label' => 'Ray-Ban Frame', 'is_service' => false, 'quantity' => 1, 'gross_amount' => '5600.00', 'unit_cost' => '2100.00'],
        ],
    ]];
    app()->instance(OpticalSource::class, $fakeOptical);

    $this->actingAs($this->user)
        ->getJson('/billing/invoices/lookup-slip?job_slip_no=SLIP-777')
        ->assertOk()
        ->assertJsonPath('order.ts_no', 'SLIP-777')
        ->assertJsonPath('order.items.0.product_label', 'Ray-Ban Frame');

    // 2. Manual Journal Entry with Customer/Payer on line & file attachment (Section 6)
    $lossAccount = Account::where('code', '5040')->firstOrFail();
    $invAccount = Account::where('code', '1209')->firstOrFail();

    $this->actingAs($this->user)->post('/accounting/journal-entries', [
        'journal_id' => Journal::where('code', 'GJ')->value('id'),
        'entry_date' => now()->toDateString(),
        'reference' => 'ADJ-001',
        'memo' => 'Cost of no-charge item',
        'attachment' => UploadedFile::fake()->create('memo.pdf', 50, 'application/pdf'),
        'lines' => [
            ['account_id' => $lossAccount->id, 'debit' => 800, 'credit' => 0, 'cost_center_id' => $this->branch->id, 'partner_id' => $this->patient->id],
            ['account_id' => $invAccount->id, 'debit' => 0, 'credit' => 800, 'cost_center_id' => $this->branch->id],
        ],
    ])->assertRedirect('/accounting/journal-entries');

    $manualEntry = JournalEntry::where('reference', 'ADJ-001')->firstOrFail();
    expect($manualEntry->attachment_name)->toBe('memo.pdf')
        ->and($manualEntry->lines()->whereNotNull('partner_id')->value('partner_id'))->toBe($this->patient->id);

    // 3. Opening Balances as of Dec 31, 2026 (Section 7)
    $this->actingAs($this->user)->post('/accounting/opening-balances/receivables', [
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->philhealth->id,
        'role' => 'payer',
        'invoice_no' => 'OB-SI-2026-99',
        'job_slip_no' => 'JS-2026-99',
        'invoice_date' => '2026-12-20',
        'amount' => 4500,
    ])->assertSessionHasNoErrors();

    $obInvoice = Invoice::where('invoice_no', 'OB-SI-2026-99')->firstOrFail();
    expect($obInvoice->is_opening_balance)->toBeTrue()
        ->and((float) $obInvoice->balance_due)->toBe(4500.0);

    // 4. Verify all new Operational Reports build cleanly (Section 9)
    $reportService = app(OperationalReportService::class);
    foreach (['sales-register', 'senior-pwd', 'cwt-2307', 'daily-closings', 'cheques-on-hand', 'bank-ledger', 'customer-statement'] as $reportKey) {
        $built = $reportService->build($reportKey, [
            'date_from' => '2026-01-01',
            'date_to' => now()->addYear()->toDateString(),
            'as_of' => now()->addYear()->toDateString(),
            'cost_center_id' => $this->branch->id,
            'bank_account_id' => $this->bank->id,
        ]);
        expect($built)->toHaveKeys(['title', 'columns', 'rows', 'summary']);
    }
});

test('Phase 1-3 Gaps: optical sales sync off by default, opening inventory posts to GL 1200, no_charge skips auto-COGS, cashier discounts, and per-branch financial statements', function () {
    // 1. Optical sales & deposit auto-sync are disabled by default to prevent double-booking with Sales Invoices
    expect(OpticalSyncService::enabledStreams())
        ->not->toContain('orders')
        ->not->toContain('payments')
        ->toContain('receipts')
        ->toContain('movements');

    // 2. Opening Inventory posts Dr 1200 / Cr 3900 under JAM Opticus and blocks duplicate posting
    $fakeOptical = new FakeOpticalSource;
    $fakeOptical->stock = [
        'on_hand_by_type' => ['frame' => 10],
        'on_hand_total' => 10,
        'on_hand_value_by_type' => ['frame' => 25000.0],
        'on_hand_value_total' => 25000.0,
        'low_stock_threshold' => 3,
        'groups' => [],
    ];
    app()->instance(OpticalSource::class, $fakeOptical);
    Cache::forget('optical.stock-summary');

    $this->actingAs($this->user)
        ->post('/accounting/opening-balances/inventory')
        ->assertSessionHasNoErrors();

    $invOb = JournalEntry::where('source_type', 'opening_inventory')->firstOrFail();
    $obLines = entryLinesByCode($invOb);
    expect($obLines['1200']['debit'])->toBe(25000.0)
        ->and($obLines['3300']['credit'])->toBe(25000.0);

    // Duplicate opening inventory post is blocked
    $this->actingAs($this->user)
        ->post('/accounting/opening-balances/inventory')
        ->assertSessionHasErrors('inventory');

    // 3. No-charge product lines must NOT auto-post COGS (Section 3.3: Accounting posts cost via manual JE)
    $noChargeInv = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-NC-001',
        'job_slip_no' => 'JS-NC-001',
        'invoice_date' => now()->toDateString(),
        'post_immediately' => true,
    ], [[
        'line_type' => 'product',
        'description' => 'Complimentary frame',
        'quantity' => 1,
        'unit_price' => 3000,
        'unit_cost' => 1200,
        'discount_type' => 'no_charge',
        'discount_reason' => 'Doctor courtesy replacement',
    ]], $this->user->id);

    expect((float) $noChargeInv->total_amount)->toBe(0.0)
        ->and(JournalEntry::where('source_type', 'invoice_cogs')->where('source_id', $noChargeInv->id)->exists())->toBeFalse();

    // Duplicate Job Slip billing is rejected
    expect(fn () => app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-NC-002',
        'job_slip_no' => 'JS-NC-001',
        'invoice_date' => now()->toDateString(),
    ], [[
        'line_type' => 'product',
        'description' => 'Duplicate slip',
        'quantity' => 1,
        'unit_price' => 1000,
        'discount_type' => 'none',
    ]], $this->user->id))->toThrow(ValidationException::class);

    // 4. Cashiers can confirm and collect discounted invoices without journal approval permissions.
    $cashier = User::factory()->create();
    $cashier->givePermissionTo(['billing.view', 'billing.manage', 'billing.collect']);
    $cashier->entities()->attach($this->entity->id, ['is_default' => true]);

    $bigDiscInv = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-DISC-25',
        'amount_paid_today' => 4200,
        'payment_method_today' => 'cash',
        'invoice_date' => now()->toDateString(),
        'post_immediately' => true,
    ], [[
        'line_type' => 'product',
        'description' => 'Special promo frame',
        'quantity' => 1,
        'unit_price' => 5600,
        'discount_type' => 'regular',
        'discount_rate' => 25,
        'discount_reason' => 'VIP 25% discount',
    ]], $cashier->id);

    expect($bigDiscInv->status)->toBe('paid')
        ->and((float) $bigDiscInv->amount_paid)->toBe(4200.0)
        ->and((float) $bigDiscInv->vat_amount)->toBe(450.0);

    // 5. Per-branch filtering on Trial Balance, Income Statement, Balance Sheet, and General Ledger
    app(InvoiceService::class)->create([
        'cost_center_id' => $this->smBranch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-SM-001',
        'invoice_date' => now()->toDateString(),
        'post_immediately' => true,
    ], [[
        'line_type' => 'product',
        'description' => 'SM branch sale',
        'quantity' => 1,
        'unit_price' => 2240,
        'discount_type' => 'none',
    ]], $this->user->id);

    $period = AccountingPeriod::query()
        ->where('status', 'open')
        ->whereDate('start_date', '<=', now()->toDateString())
        ->whereDate('end_date', '>=', now()->toDateString())
        ->firstOrFail();
    $smIs = app(FinancialStatementService::class)->incomeStatement($period->id, $this->smBranch->id);
    $allIs = app(FinancialStatementService::class)->incomeStatement($period->id);

    expect($smIs['total_revenue'])->toBe(2000.0)
        ->and($allIs['total_revenue'])->toBeGreaterThan($smIs['total_revenue']);
});

it('normalizes empty string numeric and nullable invoice line fields to null or defaults', function () {
    $invoice = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-EMPTY-STR-001',
        'invoice_date' => now()->toDateString(),
    ], [[
        'line_type' => 'product',
        'description' => 'EXCLUSIVELY MICRO FIBER',
        'quantity' => '1',
        'unit_price' => '30.00',
        'discount_type' => 'regular',
        'discount_rate' => '',
        'discount_amount' => '0.15',
        'discount_reason' => 'POS order discount',
        'unit_cost' => '',
        'tax_code_id' => '',
        'notes' => '',
    ]], $this->user->id);

    $line = $invoice->lines->firstOrFail();

    expect($line->getRawOriginal('discount_rate'))->toBeNull()
        ->and($line->getRawOriginal('tax_code_id'))->toBeNull()
        ->and($line->getRawOriginal('notes'))->toBeNull()
        ->and((float) $line->getRawOriginal('unit_cost'))->toBe(0.0)
        ->and((float) $line->discount_amount)->toBe(0.15);
});

test('POS category references post PWD lenses and frames separately with the correct acquisition costs', function () {
    $invoice = app(InvoiceService::class)->create([
        'cost_center_id' => $this->branch->id,
        'partner_id' => $this->patient->id,
        'invoice_no' => 'SI-CATEGORIES',
        'invoice_date' => now()->toDateString(),
        'pricing_type' => 'retail',
        'post_immediately' => true,
        'is_senior_pwd' => true,
        'senior_pwd_name' => 'Test patient',
        'senior_pwd_id_no' => 'PWD-1',
    ], [
        ['line_type' => 'product', 'optical_item_ref' => 'opt:frame:F1', 'description' => 'Frame', 'quantity' => 1, 'unit_price' => 2240, 'unit_cost' => 800, 'discount_type' => 'senior_pwd', 'discount_reason' => 'PWD'],
        ['line_type' => 'product', 'optical_item_ref' => 'opt:lens:L1', 'description' => 'Lens', 'quantity' => 1, 'unit_price' => 3360, 'unit_cost' => 950, 'discount_type' => 'senior_pwd', 'discount_reason' => 'PWD'],
    ], $this->user->id);
    $sales = entryLinesByCode(JournalEntry::findOrFail($invoice->journal_entry_id));
    $cost = entryLinesByCode(JournalEntry::where('source_type', 'invoice_cogs')->sole());
    expect($sales['4010']['credit'])->toBe(2000.0)
        ->and($sales['4011']['credit'])->toBe(3000.0)
        ->and($sales['4301']['debit'])->toBe(1000.0)
        ->and($sales)->not->toHaveKeys(['4300', '2100'])
        ->and($cost['5010']['debit'])->toBe(800.0)
        ->and($cost['5011']['debit'])->toBe(950.0)
        ->and($cost['1200']['credit'])->toBe(800.0)
        ->and($cost['1201']['credit'])->toBe(950.0);
});
