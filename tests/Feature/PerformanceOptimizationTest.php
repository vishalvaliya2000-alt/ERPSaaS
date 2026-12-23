<?php

use App\Models\CommercialShipment;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Tenant;
use App\Models\Transporter;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->tenantA = Tenant::create([
        'name' => 'Perf Tenant A',
        'slug' => 'perf-tenant-a',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'is_active' => true,
    ]);
    $this->userA = User::create([
        'tenant_id' => $this->tenantA->id,
        'name' => 'Owner A',
        'email' => 'owner.a@perf-test.local',
        'password' => bcrypt('password'),
        'role' => 'OWNER',
        'is_active' => true,
    ]);
    $this->userA->assignRole('OWNER');

    $this->tenantB = Tenant::create([
        'name' => 'Perf Tenant B',
        'slug' => 'perf-tenant-b',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'is_active' => true,
    ]);
    $this->userB = User::create([
        'tenant_id' => $this->tenantB->id,
        'name' => 'Owner B',
        'email' => 'owner.b@perf-test.local',
        'password' => bcrypt('password'),
        'role' => 'OWNER',
        'is_active' => true,
    ]);
    $this->userB->assignRole('OWNER');

    TenantManager::setTenant($this->tenantA);

    $cat = ProductCategory::create(['tenant_id' => $this->tenantA->id, 'name' => 'Onion', 'slug' => 'onion-a']);
    $this->product = Product::create([
        'tenant_id' => $this->tenantA->id,
        'category_id' => $cat->id,
        'product_code' => 'PRD-A-001',
        'product_name' => 'Dehydrated Onion',
        'uom' => 'KG',
        'standard_rate' => 150,
        'hsn_code' => '07122000',
        'tax_rate_percent' => 5,
        'is_active' => true,
    ]);

    $this->transporter = Transporter::create([
        'tenant_id' => $this->tenantA->id,
        'transporter_code' => 'TRN-0001',
        'transporter_name' => 'Fast Freight',
        'is_active' => true,
    ]);

    $this->customers = [];
    for ($i = 1; $i <= 5; $i++) {
        $c = Customer::create([
            'tenant_id' => $this->tenantA->id,
            'salesperson_id' => $this->userA->id,
            'customer_code' => sprintf('CUST-%04d', $i),
            'company_name' => "Buyer {$i} Pvt Ltd",
            'city' => 'Mumbai',
            'state' => 'Maharashtra',
            'payment_terms_days' => 30,
            'stage' => 'ACTIVE',
        ]);
        $this->customers[] = $c;

        $so = SalesOrder::create([
            'tenant_id' => $this->tenantA->id,
            'salesperson_id' => $this->userA->id,
            'order_number' => "SO-A-{$i}",
            'po_number' => "PO-A-{$i}",
            'customer_id' => $c->id,
            'order_date' => now()->subDays(10),
            'subtotal' => 15000,
            'tax_amount' => 0,
            'total_amount' => 15000,
            'advance_required' => 2000,
            'advance_received' => 2000,
            'balance_amount' => 13000,
            'status' => 'PARTIALLY_DISPATCHED',
        ]);

        $oi = SalesOrderItem::create([
            'tenant_id' => $this->tenantA->id,
            'sales_order_id' => $so->id,
            'product_id' => $this->product->id,
            'order_qty' => 100,
            'rate' => 150,
            'order_value' => 15000,
            'shipped_qty' => 40,
            'balance_qty' => 60,
            'status' => 'PARTIAL',
        ]);

        $shp = CommercialShipment::create([
            'tenant_id' => $this->tenantA->id,
            'shipment_number' => "SHP-A-{$i}",
            'sales_order_id' => $so->id,
            'shipment_date' => now()->subDays(5),
            'transporter' => $this->transporter->transporter_name,
            'transporter_id' => $this->transporter->id,
            'lr_number' => "LRA{$i}",
            'freight_payment_type' => 'PAID',
            'freight_amount' => 1000,
            'status' => 'IN_TRANSIT',
        ]);

        $inv = Invoice::create([
            'tenant_id' => $this->tenantA->id,
            'salesperson_id' => $this->userA->id,
            'invoice_number' => "INV-A-{$i}",
            'customer_id' => $c->id,
            'sales_order_id' => $so->id,
            'commercial_shipment_id' => $shp->id,
            'invoice_date' => now()->subDays(4),
            'due_date' => now()->addDays(26),
            'material_subtotal' => 10000,
            'freight_amount' => 0,
            'subtotal' => 10000,
            'gst_amount' => 500,
            'total_amount' => 10500,
            'amount_received' => 0,
            'balance_due' => 10500,
            'status' => 'ISSUED',
        ]);

        PaymentReceipt::create([
            'tenant_id' => $this->tenantA->id,
            'receipt_number' => "ADV-A-{$i}",
            'customer_id' => $c->id,
            'sales_order_id' => $so->id,
            'invoice_id' => null,
            'receipt_type' => 'PO_ADVANCE',
            'receipt_date' => now()->subDays(9),
            'amount_received' => 2000,
            'payment_mode' => 'RTGS',
        ]);

        if ($i === 1) {
            CreditDebitNote::create([
                'tenant_id' => $this->tenantA->id,
                'note_number' => 'CN-A-1',
                'note_type' => 'CREDIT_NOTE',
                'customer_id' => $c->id,
                'invoice_id' => $inv->id,
                'note_date' => now()->subDays(2),
                'subtotal' => 1000,
                'gst_amount' => 50,
                'total_amount' => 1050,
                'status' => 'ISSUED',
                'reason' => 'Shortage adjustment',
            ]);
        }
    }
});

function countQueriesFor(callable $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = $callback();
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    return ['count' => count($log), 'log' => $log, 'result' => $result];
}

it('avoids N+1 payment_receipts and credit_debit_notes queries on /customers', function () {
    $run = countQueriesFor(fn () => $this->actingAs($this->userA)->get('/customers'));
    $run['result']->assertOk();

    $perOrderReceiptQueries = collect($run['log'])->filter(
        fn ($q) => str_contains($q['query'], 'payment_receipts') && str_contains($q['query'], 'sum(`amount_received`)')
    );

    expect($perOrderReceiptQueries)->toHaveCount(0);
    expect($run['count'])->toBeLessThanOrEqual(40);
    // Live KPI accuracy: 5 * 10500 - 5 * 2000 (advances) - 1050 (CN) = 41,450
    $run['result']->assertSee('41,450');
});

it('consolidates shipment status counts into a single query on /shipments', function () {
    $run = countQueriesFor(fn () => $this->actingAs($this->userA)->get('/shipments'));
    $run['result']->assertOk();

    $statusCountQueries = collect($run['log'])->filter(
        fn ($q) => str_contains($q['query'], 'commercial_shipments') && str_contains($q['query'], 'count(*)')
    );

    expect($statusCountQueries)->toHaveCount(1);
    expect($run['count'])->toBeLessThanOrEqual(28);
});

it('removes per-request notifications schema lookup from AppServiceProvider', function () {
    $run = countQueriesFor(fn () => $this->actingAs($this->userA)->get('/products'));
    $run['result']->assertOk();

    $infoSchemaQueries = collect($run['log'])->filter(
        fn ($q) => str_contains($q['query'], 'information_schema') || str_contains($q['query'], 'pragma table_')
    );

    expect($infoSchemaQueries)->toHaveCount(0);
    expect($run['count'])->toBeLessThanOrEqual(12);
});

it('avoids N+1 LR document exists queries on dashboard active shipments', function () {
    Cache::flush();
    $run = countQueriesFor(fn () => $this->actingAs($this->userA)->get('/'));
    $run['result']->assertOk();

    $lrExistsQueries = collect($run['log'])->filter(
        fn ($q) => str_contains($q['query'], 'business_documents') && str_contains(strtolower($q['query']), 'exists(')
    );

    expect($lrExistsQueries)->toHaveCount(0);
});

it('preserves strict tenant isolation on cached dashboard analytics', function () {
    Cache::flush();

    $this->actingAs($this->userA)->get('/')->assertOk()->assertSee('₹');

    TenantManager::setTenant($this->tenantB);
    $resB = $this->actingAs($this->userB)->get('/');
    $resB->assertOk();
    $resB->assertDontSee('Buyer 1 Pvt Ltd');
    $resB->assertDontSee('LRA1');

    // Tenant B cannot view Tenant A's customer profile
    $this->actingAs($this->userB)->get('/customers/'.$this->customers[0]->public_id)->assertNotFound();
});
