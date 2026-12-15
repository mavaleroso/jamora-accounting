<?php

use App\Models\Entity;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\SyncDocument;
use App\Models\SyncRun;
use App\Models\User;
use App\Services\Optical\OpticalApiClient;
use App\Services\Optical\OpticalInvoiceWriter;
use App\Services\Optical\OpticalSource;
use App\Support\EntityContext;
use Database\Seeders\AccountingSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['JAM_OPTICUS' => 'JAM Opticus', 'A_JAMORA' => 'A. Jamora Optical', 'AL_JAMORA' => 'AL Jamora Optical'] as $code => $name) {
        Entity::create(['code' => $code, 'name' => $name, 'is_active' => true]);
    }
    $this->seed(AccountingSetupSeeder::class);

    $jam = Entity::where('code', 'JAM_OPTICUS')->firstOrFail();
    app(EntityContext::class)->set($jam);

    config([
        'optical.api_base_url' => 'http://optical-new.test',
        'optical.api_token' => 'test-token',
        'optical.auto_refresh_seconds' => 0,
        'optical.write_back_invoices' => true,
    ]);
});

function createBillingUser(): User
{
    $user = User::factory()->create();
    $jam = Entity::where('code', 'JAM_OPTICUS')->firstOrFail();
    $user->entities()->attach($jam->id, ['is_default' => true]);
    foreach (['billing.view', 'billing.manage', 'journals.approve'] as $perm) {
        Permission::findOrCreate($perm, 'web');
    }
    $user->givePermissionTo(['billing.view', 'billing.manage', 'journals.approve']);

    return $user;
}

function fakeOrderPayload(array $overrides = []): array
{
    return array_merge([
        'id' => 901,
        'ts_no' => '26-12-00901',
        'accounting_entity_code' => 'JAM_OPTICUS',
        'branch' => 'Centro',
        'is_wholesale_order' => true,
        'wholesale_client_id' => 42,
        'wholesale_client_name' => 'Opticus Partner Clinic',
        'patient_id' => null,
        'walkin_name' => null,
        'customer_name' => 'Opticus Partner Clinic',
        'payable_total' => '2800.00',
        'total_amount' => '2800.00',
        'amount_paid' => '0.00',
        'payment_status' => 'unpaid',
        'category' => null,
        'category_vat_exempt' => false,
        'delivered_at' => '2026-12-15T08:00:00+08:00',
        'deleted_at' => null,
        'items' => [
            [
                'id' => 1,
                'products_type' => 'App\\Models\\Frame',
                'products_id' => 10,
                'stock_type' => 'frame',
                'is_service' => false,
                'product_label' => 'Rayban RB-10',
                'product_code' => 'RB-10',
                'quantity' => 1,
                'gross_amount' => '2800.00',
                'discount_amount' => '0.00',
                'amount' => '2800.00',
                'unit_cost' => '1000.00',
            ],
        ],
    ], $overrides);
}

test('OpticalSource resolves to OpticalApiClient and reads over HTTP API without direct DB', function () {
    expect(app(OpticalSource::class))->toBeInstanceOf(OpticalApiClient::class)
        ->and(config('database.connections.optical'))->toBeNull()
        ->and(config('database.connections.optical_write'))->toBeNull();

    Http::fake([
        'http://optical-new.test/api/v1/accounting/orders*' => Http::response(['data' => []], 200),
        'http://optical-new.test/api/v1/accounting/inventory/stock-summary' => Http::response(['data' => ['on_hand_total' => 5, 'on_hand_value_total' => 12500.0]], 200),
        'http://optical-new.test/api/v1/accounting/catalog' => Http::response(['data' => [['id' => 'opt:frame:RB-10', 'sku' => 'RB-10', 'name' => 'Rayban']]], 200),
    ]);

    $source = app(OpticalSource::class);
    expect($source->problem())->toBeNull()
        ->and($source->stockSummary()['on_hand_total'])->toBe(5)
        ->and($source->catalogItems())->toHaveCount(1);
});

test('navigating pages never triggers background sync or writes optical rows', function () {
    Http::fake();

    $user = createBillingUser();
    $this->actingAs($user)
        ->get('/overview')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(SyncRun::count())->toBe(0)
        ->and(SyncDocument::count())->toBe(0)
        ->and(Partner::where('external_source', 'optical')->count())->toBe(0);
});

test('opening invoice create form for an optical order does not save Partner until posted', function () {
    $order = fakeOrderPayload([
        'amount_paid' => '1500.00',
        'payment_status' => 'partial',
        'payment_type' => 'e_wallet',
    ]);
    Http::fake([
        'http://optical-new.test/api/v1/accounting/services' => Http::response(['data' => []], 200),
        'http://optical-new.test/api/v1/accounting/orders*' => Http::response(['data' => [$order], 'meta' => ['total' => 1]], 200),
        'http://optical-new.test/api/v1/accounting/catalog' => Http::response(['data' => []], 200),
        'http://optical-new.test/api/v1/accounting/orders/901/invoice' => Http::response([
            'data' => [
                'order_id' => 901,
                'ts_no' => '26-12-00901',
                'si_no' => 'SI-2026-0001',
                'marked_sold_count' => 1,
                'note' => 'Linked to optical-new Job Slip 26-12-00901 (Order #901), stamped SI SI-2026-0001, marked 1 stock item(s) sold.',
            ],
        ], 200),
    ]);

    $user = createBillingUser();

    // 1. Open create form: must NOT create Partner or Invoice, and should prefill amount_paid + payment_method
    $this->actingAs($user)
        ->get('/billing/invoices/create?optical_order_id=901')
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->where('prefillOrder.amount_paid', '1500.00')
            ->where('prefillOrder.payment_method', 'gcash')
        );

    expect(Partner::where('external_source', 'optical')->count())->toBe(0)
        ->and(Invoice::count())->toBe(0);

    // 2. Post the invoice: now Partner, Invoice, GL/COGS, and optical-new API write-back happen
    $response = $this->actingAs($user)->post('/billing/invoices', [
        'optical_order_id' => 901,
        'cost_center_id' => \App\Models\CostCenter::first()?->id,
        'partner_id' => null,
        'optical_customer' => [
            'code' => 'OPT-C42',
            'name' => 'Opticus Partner Clinic',
            'type' => 'wholesale',
            'external_id' => 'client:42',
        ],
        'invoice_no' => 'SI-2026-0001',
        'bir_si_or_no' => 'SI-2026-0001',
        'job_slip_no' => '26-12-00901',
        'invoice_date' => '2026-12-15',
        'due_date' => '2026-12-15',
        'pricing_type' => 'wholesale',
        'post_immediately' => true,
        'amount_paid_today' => '0.00',
        'lines' => [
            [
                'line_type' => 'product',
                'optical_item_ref' => 'opt:frame:RB-10',
                'description' => 'Rayban RB-10',
                'quantity' => 1,
                'unit_price' => 2800,
                'discount_type' => 'none',
                'unit_cost' => 1000,
            ],
        ],
    ]);

    $response->assertSessionHasNoErrors()->assertRedirect();

    expect(Partner::where('code', 'OPT-C42')->exists())->toBeTrue()
        ->and(Invoice::where('optical_order_id', 901)->where('optical_sync_status', 'synced')->exists())->toBeTrue();

    Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/api/v1/accounting/orders/901/invoice')
        && $req->method() === 'POST'
        && $req['si_no'] === 'SI-2026-0001');
});

test('OpticalInvoiceWriter updates payment status via HTTP API', function () {
    Http::fake([
        'http://optical-new.test/api/v1/accounting/orders/901/payment-status' => Http::response(['data' => ['order_id' => 901]], 200),
    ]);

    $partner = Partner::create([
        'entity_id' => app(EntityContext::class)->id(),
        'code' => 'OPT-C42',
        'name' => 'Opticus Partner Clinic',
        'type' => 'wholesale',
        'is_active' => true,
    ]);

    $invoice = Invoice::create([
        'entity_id' => app(EntityContext::class)->id(),
        'partner_id' => $partner->id,
        'invoice_no' => 'SI-2026-0002',
        'optical_order_id' => 901,
        'invoice_date' => '2026-12-15',
        'due_date' => '2026-12-15',
        'total_amount' => 2800,
        'amount_paid' => 1400,
        'balance_due' => 1400,
        'status' => 'confirmed',
    ]);

    app(OpticalInvoiceWriter::class)->syncPaymentStatus($invoice);

    Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/api/v1/accounting/orders/901/payment-status')
        && $req->method() === 'PATCH'
        && $req['payment_status'] === 'partial');
});

test('optical health endpoint reports connected and offline states for the navbar badge', function () {
    $user = createBillingUser();

    Http::fake([
        'http://optical-new.test/api/v1/accounting/orders*' => Http::sequence()
            ->push(['data' => []], 200)
            ->push(['message' => 'Server Error'], 500),
    ]);

    $this->actingAs($user)
        ->getJson('/integration/optical/health?fresh=1')
        ->assertSuccessful()
        ->assertJson([
            'configured' => true,
            'connected' => true,
            'label' => 'http://optical-new.test',
            'problem' => null,
        ]);

    $this->actingAs($user)
        ->getJson('/integration/optical/health?fresh=1')
        ->assertSuccessful()
        ->assertJson([
            'configured' => true,
            'connected' => false,
            'problem' => 'Optical-new API returned HTTP 500.',
        ]);
});

test('posting an invoice ignores tampered lines or prices and uses authoritative Optical POS order data', function () {
    $order = fakeOrderPayload();
    Http::fake([
        'http://optical-new.test/api/v1/accounting/orders*' => Http::response(['data' => [$order], 'meta' => ['total' => 1]], 200),
        'http://optical-new.test/api/v1/accounting/orders/901/invoice' => Http::response([
            'data' => [
                'order_id' => 901,
                'ts_no' => '26-12-00901',
                'si_no' => 'SI-2026-0099',
                'marked_sold_count' => 1,
                'note' => 'Synced.',
            ],
        ], 200),
    ]);

    $user = createBillingUser();
    $response = $this->actingAs($user)->post('/billing/invoices', [
        'optical_order_id' => 901,
        'cost_center_id' => \App\Models\CostCenter::first()?->id,
        'partner_id' => null,
        'invoice_no' => 'SI-2026-0099',
        'bir_si_or_no' => 'SI-2026-0099',
        'invoice_date' => '2026-12-15',
        'due_date' => '2026-12-15',
        'pricing_type' => 'retail',
        'post_immediately' => true,
        'lines' => [
            [
                'line_type' => 'product',
                'description' => 'Tampered Item',
                'quantity' => 99,
                'unit_price' => 1.00,
                'discount_type' => 'none',
            ],
        ],
    ]);

    $response->assertSessionHasNoErrors()->assertRedirect();

    $invoice = Invoice::where('invoice_no', 'SI-2026-0099')->with('lines')->firstOrFail();
    expect((float) $invoice->total_amount)->toBe(2800.0)
        ->and($invoice->pricing_type)->toBe('wholesale')
        ->and($invoice->lines)->toHaveCount(1)
        ->and($invoice->lines->first()->description)->toBe('Rayban RB-10')
        ->and((float) $invoice->lines->first()->quantity)->toBe(1.0);
});
