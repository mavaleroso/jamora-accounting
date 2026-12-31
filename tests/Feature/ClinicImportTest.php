<?php

use App\Http\Controllers\ClinicLedgerController;
use App\Models\BankAccount;
use App\Models\Entity;
use App\Models\User;
use App\Services\Optical\ClinicImport;
use App\Services\Optical\ClinicPosting;
use App\Services\Optical\ClinicReconciliation;
use App\Services\Optical\ClinicValuation;
use App\Services\Reports\AgingReportService;
use App\Services\Reports\OperationalReportService;
use App\Support\EntityContext;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\BankAccountSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('routes unpaid transfers and imports once', function (string $clinic, array $codes) {
    $s = app(ClinicImport::class);
    expect($s::accounts($clinic))->toBe($codes);
    $row = ['cursor' => 1, 'event' => ['occurred_at' => now()->toIso8601String(), 'version' => 2, 'uuid' => (string) Str::uuid(), 'transfer' => (string) Str::uuid(), 'revision' => 1, 'clinic' => $clinic, 'order_id' => 1, 'slip' => 'A1', 'lines' => [['line_uuid' => (string) Str::uuid(), 'stock' => 'frame:1', 'quantity' => 1, 'cost_cents' => 150000, 'unit_cents' => 150000]], 'delta_cents' => 150000]];
    $s->receive($row);
    $s->receive($row);
    expect(DB::table('clinic_documents')->value('total_cents'))->toEqual(150000);
    expect(DB::table('clinic_documents')->value('posted_cents'))->toEqual(0);
    foreach (['JAM_OPTICUS', 'A_JAMORA', 'AL_JAMORA'] as $code) {
        Entity::create(['code' => $code, 'name' => $code, 'is_active' => true]);
    }
    $this->seed(AccountingSetupSeeder::class);
    app(EntityContext::class)->set(Entity::where('code', 'JAM_OPTICUS')->first());
    $user = User::factory()->create();
    foreach (['journals.approve', 'clinic.post'] as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission));
    }
    config(['clinic.approved' => [$clinic], 'clinic.ajo_input_vat' => true]);
    $p = app(ClinicPosting::class);
    if ($clinic === 'A_JAMORA') {
        config(['clinic.ajo_input_vat' => null]);
        expect(fn () => $p->approve($row['event']['uuid'], $user, 'SI-1'))->toThrow(ValidationException::class);
        expect(DB::table('clinic_inbox')->value('jam_approval'))->toBeNull();
        config(['clinic.ajo_input_vat' => true]);
    }
    $p->approve($row['event']['uuid'], $user, 'SI-'.$row['cursor']);
    expect(DB::table('clinic_inbox')->where('uuid', $row['event']['uuid'])->value('status'))->toBe('review');
    app(EntityContext::class)->runAs(Entity::where('code', $clinic)->first(), fn () => $p->approve($row['event']['uuid'], $user));
    $reports = app(OperationalReportService::class);
    $register = $reports->build('sales-register', []);
    expect($register['rows'])->toHaveCount($clinic === 'A_JAMORA' ? 1 : 0);
    if ($clinic === 'A_JAMORA') {
        expect($register['rows'][0]['invoice_no'])->toBe('SI-1');
        expect($reports->build('vat-summary', [])['totals']['output_vat'])->toBe(160.71);
        app(EntityContext::class)->runAs(Entity::where('code', $clinic)->first(), function () use ($reports) {
            expect($reports->build('vat-summary', [])['totals']['input_vat'])->toBe(160.71);
        });
    }
    $this->seed(BankAccountSeeder::class);
    $bank = BankAccount::where('code', 'BANK1')->firstOrFail()->id;
    $banks = ['JAM_OPTICUS' => $bank, $clinic => $clinic === 'A_JAMORA' ? $bank : BankAccount::withoutGlobalScope('entity')->where('code', 'BANK5')->firstOrFail()->id];
    $p->settle($clinic, 'R1', [$row['event']['transfer'] => 50000], $user, null, $banks);
    $aging = app(AgingReportService::class);
    $expected = $clinic === 'A_JAMORA' ? 1000 : 0;
    expect($aging->build('ar', today()->toDateString())['totals']['total'])->toEqual($expected);
    expect($reports->build('customer-statement', [])['totals']['balance_due'])->toEqual($expected);
    app(EntityContext::class)->runAs(Entity::where('code', $clinic)->first(), function () use ($aging, $expected) {
        expect($aging->build('ap', today()->toDateString())['totals']['total'])->toEqual($expected);
    });
    $user->givePermissionTo('clinic.view');
    $this->actingAs($user);
    $request = Request::create('/clinic-transfers', 'GET', ['clinic' => $clinic]);
    $request->setUserResolver(fn () => $user);
    $view = app(ClinicLedgerController::class)($request);
    $request->headers->set('X-Inertia', 'true');
    $page = $view->toResponse($request);
    expect($page->getData(true)['props']['payments']['data'][0]['reference'])->toBe('PAY-R1');
    expect(DB::table('clinic_documents')->value('settled_cents'))->toEqual(50000);
    $check = app(ClinicReconciliation::class)->totals($clinic);
    expect($check['matched'])->toBeTrue();
    expect($check['jam'])->toBe(100000);
    config(['optical.api_base_url' => 'https://pos.test', 'optical.api_token' => 'test']);
    Http::fake(['*/transfers?*' => Http::response(['data' => []]), '*' => Http::response([], 200)]);
    $s->sync();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/settlement-status') && $request['settled_cents'] === 50000 && $request['allocations'][0]['reference'] === 'PAY-R1');
    $p->settle($clinic, '', [], $user, 'PAY-R1');
    expect(DB::table('clinic_documents')->value('settled_cents'))->toEqual(0);
    if ($banks) {
        expect(DB::table('bank_transactions')->where('source_type', 'clinic_transfer')->count())->toEqual(4);
    }
    $row['cursor'] = 2;
    $row['event']['revision'] = 2;
    $row['event']['uuid'] = (string) Str::uuid();
    $row['event']['lines'][0]['quantity'] = -1;
    $row['event']['delta_cents'] = -150000;
    $s->receive($row);
    $p->approve($row['event']['uuid'], $user, 'SI-'.$row['cursor']);
    expect(DB::table('clinic_inbox')->where('uuid', $row['event']['uuid'])->value('status'))->toBe('review');
    app(EntityContext::class)->runAs(Entity::where('code', $clinic)->first(), fn () => $p->approve($row['event']['uuid'], $user));
    expect(DB::table('clinic_documents')->value('total_cents'))->toEqual(0);
    expect(DB::table('clinic_documents')->value('posted_cents'))->toEqual(0);
    expect(DB::table('clinic_postings')->count())->toBe(4);
    if ($clinic === 'A_JAMORA') {
        expect($reports->build('daily-sales', [])['totals']['net'])->toEqual(0)
            ->and($reports->build('vat-summary', [])['totals']['output_vat'])->toEqual(0)
            ->and($reports->build('cogs', [])['totals']['cogs'])->toEqual(0);
    }
    $row['cursor'] = 3;
    $row['event']['revision'] = 3;
    $row['event']['uuid'] = (string) Str::uuid();
    $row['event']['delta_cents'] = 150000;
    $row['event']['lines'][0]['quantity'] = 1;
    $row['event']['lines'][0]['cost_cents'] = 50000;
    if ($clinic === 'AL_JAMORA') {
        expect(fn () => $s->receive($row))->toThrow(HttpException::class);

        return;
    }
    $s->receive($row);
    expect(fn () => $p->approve($row['event']['uuid'], $user))->toThrow(ValidationException::class);
    $p->approve($row['event']['uuid'], $user, 'SI-3');
    app(EntityContext::class)->runAs(Entity::where('code', $clinic)->first(), fn () => $p->approve($row['event']['uuid'], $user));
    expect(ClinicValuation::costs($row['event']['transfer']))->toBe([$row['event']['lines'][0]['line_uuid'] => 133929]);
    expect(DB::table('clinic_documents')->value('posted_cents'))->toEqual(150000);
    expect(app(ClinicReconciliation::class)->totals($clinic)['matched'])->toBeTrue();
})->with([['A_JAMORA', ['1100', '2000']], ['AL_JAMORA', ['1120', '2230']]]);

it('matches the workbook branch and wholesale journals including nonrecoverable VAT', function () {
    $event = ['clinic' => 'A_JAMORA', 'lines' => [['stock' => 'frame:1', 'quantity' => 1, 'cost_cents' => 80000, 'unit_cents' => 112000]]];
    $entries = ClinicValuation::entries($event, true);
    expect($entries['JAM_OPTICUS'])->toBe([[1200, -80000], [1100, 112000], [4020, -100000], [2100, -12000], [5010, 80000]])
        ->and($entries['A_JAMORA'])->toBe([[1200, 100000], [1310, 12000], [2000, -112000]])
        ->and(ClinicValuation::entries($event, false)['A_JAMORA'])->toBe([[1200, 112000], [2000, -112000]]);
    $event['clinic'] = 'AL_JAMORA';
    $event['lines'][0]['unit_cents'] = 80000;
    expect(ClinicValuation::entries($event, false))->toBe([
        'JAM_OPTICUS' => [[1200, -80000], [1120, 80000]], 'AL_JAMORA' => [[1200, 80000], [2230, -80000]],
    ]);
});

it('shows missing prices to Accounting until the next valued sync without creating a financial document', function () {
    config(['optical.api_base_url' => 'https://pos.test', 'optical.api_token' => 'test']);
    $pending = ['clinic' => 'A_JAMORA', 'order_id' => 12, 'slip' => 'TS-12', 'stock' => 'frame:8726', 'code' => '0173B'];
    Http::fakeSequence()->push(['data' => [], 'pending_valuation' => [$pending]])->push(['data' => [], 'pending_valuation' => []]);
    $import = app(ClinicImport::class);
    $import->sync();
    expect(cache('clinic.pending_valuation')['items'])->toBe([$pending])
        ->and(DB::table('clinic_documents')->count())->toBe(0);
    $import->sync();
    expect(cache('clinic.pending_valuation')['items'])->toBe([]);
});

it('checks pending valuations without importing events and marks stale data when offline', function () {
    config(['optical.api_base_url' => 'https://pos.test', 'optical.api_token' => 'test']);
    Http::fakeSequence()->push(['pending_valuation' => [['code' => '0173B']]])->pushStatus(503);
    $service = app(ClinicImport::class);
    expect($service->pendingValuation()['items'][0]['code'])->toBe('0173B');
    $this->travel(1)->minute();
    $stale = $service->pendingValuation();
    expect($stale['offline'])->toBeTrue()->and($stale['items'][0]['code'])->toBe('0173B');
    Http::assertSent(fn ($request) => $request->method() === 'GET' && $request['pending_only'] == 1);
    expect(DB::table('clinic_inbox')->count())->toBe(0);
});

it('imports history by order ID without creating receivables or journal events', function () {
    config(['optical.api_base_url' => 'https://pos.test', 'optical.api_token' => 'test']);
    $row = ['order_id' => 42, 'clinic' => 'A_JAMORA', 'slip' => 'TEST-42', 'ordered_at' => '2026-09-01 09:00:00',
        'captured_at' => '2026-12-01 09:00:00', 'released' => 1, 'units' => 1, 'value_cents' => null,
        'items' => json_encode([['code' => 'Z', 'stock' => 'frame:1', 'value' => null, 'quantity' => 1]])];
    Http::fake(fn ($r) => Http::response(['data' => $r['after'] == 0 ? [$row] : []]));
    $this->artisan('clinic:history')->assertSuccessful();
    $this->artisan('clinic:history')->assertSuccessful();
    $this->assertDatabaseCount('clinic_order_history', 1);
    $this->assertDatabaseCount('clinic_documents', 0);
    $this->assertDatabaseCount('clinic_inbox', 0);
});
