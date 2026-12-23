<?php

use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\DocumentVersion;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\ReorderOpportunity;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use App\Models\Tenant;
use App\Models\Transporter;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DashboardAnalyticsService;
use App\Services\ReorderOpportunityService;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

afterEach(function () {
    TenantManager::clear();
});

function prvCreateTenant(string $suffix, array $overrides = []): Tenant
{
    return Tenant::create(array_merge([
        'name' => "Vertix Redesign Tenant {$suffix}",
        'slug' => "vertix-redesign-{$suffix}-".uniqid(),
        'industry' => 'Agro Dehydration',
        'plan' => 'Enterprise',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_number' => '24AAACV1234A1Z5',
        'city' => 'Mahuva',
        'state' => 'Gujarat',
        'country' => 'India',
        'invoice_prefix' => 'INV',
        'quotation_prefix' => 'QUO',
        'po_prefix' => 'PO',
        'shipment_prefix' => 'SHP',
        'is_active' => true,
        'settings' => [],
    ], $overrides));
}

function prvCreateUser(Tenant $tenant, string $role = 'ADMIN', string $prefix = 'user', array $overrides = []): User
{
    $user = User::factory()->create(array_merge([
        'tenant_id' => $tenant->id,
        'name' => ucfirst($prefix).' '.$role,
        'email' => "{$prefix}_".uniqid()."@tenant{$tenant->id}.test",
        'role' => $role,
        'is_active' => true,
    ], $overrides));

    if (Role::where('name', $role)->exists()) {
        $user->syncRoles([$role]);
    }

    return $user;
}

function prvCreateProduct(Tenant $tenant, array $overrides = []): Product
{
    return TenantManager::runAsTenant($tenant, function () use ($tenant, $overrides): Product {
        $categoryId = $overrides['category_id'] ?? ProductCategory::firstOrCreate(
            ['tenant_id' => $tenant->id, 'slug' => 'onion'],
            ['name' => 'Onion Products']
        )->id;

        return Product::create(array_merge([
            'tenant_id' => $tenant->id,
            'category_id' => $categoryId,
            'product_code' => 'DWOP-'.strtoupper(substr(uniqid(), -5)),
            'product_name' => 'White Onion Powder '.uniqid(),
            'uom' => 'KG',
            'standard_rate' => 150.00,
            'standard_cost' => 100.00,
            'tax_rate_percent' => 5.00,
            'hsn_code' => '07122000',
            'packaging' => '25 KG HDPE Bag',
            'is_active' => true,
        ], $overrides));
    });
}

function prvCreateCustomer(Tenant $tenant, ?User $salesperson = null, array $overrides = []): Customer
{
    return TenantManager::runAsTenant($tenant, function () use ($tenant, $salesperson, $overrides): Customer {
        return Customer::create(array_merge([
            'tenant_id' => $tenant->id,
            'salesperson_id' => $salesperson?->id,
            'company_name' => 'Buyer Corp '.uniqid(),
            'trade_name' => 'Buyer Trade',
            'gst_number' => '24AABCB1234C1Z1',
            'primary_contact_person' => 'Ramesh Patel',
            'primary_phone' => '9876543210',
            'primary_email' => 'buyer@example.test',
            'city' => 'Ahmedabad',
            'state' => 'Gujarat',
            'country' => 'India',
            'payment_terms_days' => 30,
            'stage' => 'ACTIVE',
            'health_score' => 'HEALTHY',
            'outstanding_amount' => 0.00,
        ], $overrides));
    });
}

/**
 * @return array{0: SalesOrder, 1: SalesOrderItem}
 */
function prvCreateOrderWithItem(
    Tenant $tenant,
    Customer $customer,
    Product $product,
    float $qty,
    float $rate,
    array $orderOverrides = [],
    array $itemOverrides = []
): array {
    return TenantManager::runAsTenant($tenant, function () use ($tenant, $customer, $product, $qty, $rate, $orderOverrides, $itemOverrides): array {
        $val = round($qty * $rate, 2);
        $order = SalesOrder::create(array_merge([
            'tenant_id' => $tenant->id,
            'salesperson_id' => $customer->salesperson_id,
            'customer_id' => $customer->id,
            'order_number' => 'SO-'.strtoupper(substr(uniqid(), -6)),
            'po_number' => 'PO-'.strtoupper(substr(uniqid(), -6)),
            'po_date' => Carbon::today(),
            'order_date' => Carbon::today(),
            'subtotal' => $val,
            'tax_amount' => 0.00,
            'total_amount' => $val,
            'balance_amount' => $val,
            'payment_terms' => '30 Days Credit',
            'status' => 'CONFIRMED',
        ], $orderOverrides));

        $item = SalesOrderItem::create(array_merge([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $order->id,
            'product_id' => $product->id,
            'order_qty' => $qty,
            'rate' => $rate,
            'order_value' => $val,
            'shipped_qty' => 0.00,
            'balance_qty' => $qty,
            'status' => 'PENDING',
        ], $itemOverrides));

        return [$order, $item];
    });
}

/**
 * @return array{0: CommercialShipment, 1: CommercialShipmentItem}
 */
function prvCreateShipmentForOrderItem(
    Tenant $tenant,
    SalesOrder $order,
    SalesOrderItem $orderItem,
    float $qty,
    array $shipmentOverrides = []
): array {
    return TenantManager::runAsTenant($tenant, function () use ($tenant, $order, $orderItem, $qty, $shipmentOverrides): array {
        $shipment = CommercialShipment::create(array_merge([
            'tenant_id' => $tenant->id,
            'shipment_number' => 'SHP-'.strtoupper(substr(uniqid(), -6)),
            'sales_order_id' => $order->id,
            'shipment_date' => Carbon::today(),
            'transporter' => 'Saurashtra Roadlines',
            'lr_number' => 'LR-'.strtoupper(substr(uniqid(), -6)),
            'destination' => 'Mumbai',
            'freight_payment_type' => 'TO_PAY',
            'freight_amount' => 0.00,
            'status' => 'DISPATCHED',
        ], $shipmentOverrides));

        $shipItem = CommercialShipmentItem::create([
            'tenant_id' => $tenant->id,
            'commercial_shipment_id' => $shipment->id,
            'sales_order_item_id' => $orderItem->id,
            'quantity' => $qty,
            'unit_value' => (float) $orderItem->rate,
            'total_value' => round($qty * (float) $orderItem->rate, 2),
        ]);

        if (strtoupper((string) $shipment->status) !== 'CANCELLED') {
            $newShipped = round((float) $orderItem->shipped_qty + $qty, 2);
            $newBalance = max(0.0, round((float) $orderItem->order_qty - $newShipped, 2));
            $orderItem->update([
                'shipped_qty' => $newShipped,
                'balance_qty' => $newBalance,
                'status' => $newBalance <= 0 ? 'COMPLETED' : 'PARTIAL',
            ]);
        }

        return [$shipment, $shipItem];
    });
}

function prvValidPdfBytes(): string
{
    return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
}

function prvValidPngUpload(string $name = 'sample.png'): UploadedFile
{
    return UploadedFile::fake()->image($name, 120, 120);
}

// ============================================================================
// SECTION 1: Dashboard Average Monthly Sales (Sec 4)
// ============================================================================

test('dashboard average monthly sales isolates users, tenants, period, cancelled invoices, and avoids double counting orders', function () {
    $tenantA = prvCreateTenant('dash-a');
    $tenantB = prvCreateTenant('dash-b');

    $userA = prvCreateUser($tenantA, 'SALES', 'alice');
    $userB = prvCreateUser($tenantA, 'SALES', 'bob');
    $userEmpty = prvCreateUser($tenantA, 'SALES', 'charlie');
    $userTenantB = prvCreateUser($tenantB, 'SALES', 'david');

    $custA = prvCreateCustomer($tenantA, $userA);
    $custB = prvCreateCustomer($tenantB, $userTenantB);
    $prodA = prvCreateProduct($tenantA);

    $now = Carbon::now();
    $fyStartYear = ($now->month >= 4) ? $now->year : $now->year - 1;
    $expectedPeriodLabel = 'FY '.$fyStartYear.'-'.substr((string) ($fyStartYear + 1), 2);
    $fyApril = Carbon::create($fyStartYear, 4, 10);
    $fyMay = Carbon::create($fyStartYear, 5, 15);
    $fyJune = Carbon::create($fyStartYear, 6, 12);
    $prevFyDate = Carbon::create($fyStartYear - 1, 12, 15);

    TenantManager::runAsTenant($tenantA, function () use ($tenantA, $custA, $prodA, $userA, $userB, $fyApril, $fyMay, $fyJune, $prevFyDate) {
        // Large SalesOrder for User A — must NOT be double-counted alongside invoices
        prvCreateOrderWithItem($tenantA, $custA, $prodA, 1000, 500, [
            'salesperson_id' => $userA->id,
            'order_date' => $fyApril,
        ]);

        // Qualifying invoices for User A across 2 distinct months in active FY: 60,000 + 40,000 = 100,000 / 2 = 50,000
        Invoice::create([
            'tenant_id' => $tenantA->id,
            'salesperson_id' => $userA->id,
            'customer_id' => $custA->id,
            'invoice_number' => 'INV-A-APR',
            'invoice_date' => $fyApril,
            'due_date' => $fyApril->copy()->addDays(30),
            'subtotal' => 60000,
            'gst_amount' => 0,
            'total_amount' => 60000,
            'balance_due' => 60000,
            'status' => 'ISSUED',
        ]);
        Invoice::create([
            'tenant_id' => $tenantA->id,
            'salesperson_id' => $userA->id,
            'customer_id' => $custA->id,
            'invoice_number' => 'INV-A-MAY',
            'invoice_date' => $fyMay,
            'due_date' => $fyMay->copy()->addDays(30),
            'subtotal' => 40000,
            'gst_amount' => 0,
            'total_amount' => 40000,
            'balance_due' => 40000,
            'status' => 'PAID',
        ]);

        // Cancelled & Void invoices for User A — must be excluded
        Invoice::create([
            'tenant_id' => $tenantA->id,
            'salesperson_id' => $userA->id,
            'customer_id' => $custA->id,
            'invoice_number' => 'INV-A-CANC',
            'invoice_date' => $fyJune,
            'due_date' => $fyJune->copy()->addDays(30),
            'subtotal' => 99000,
            'gst_amount' => 0,
            'total_amount' => 99000,
            'balance_due' => 0,
            'status' => 'CANCELLED',
        ]);
        Invoice::create([
            'tenant_id' => $tenantA->id,
            'salesperson_id' => $userA->id,
            'customer_id' => $custA->id,
            'invoice_number' => 'INV-A-VOID',
            'invoice_date' => $fyJune,
            'due_date' => $fyJune->copy()->addDays(30),
            'subtotal' => 88000,
            'gst_amount' => 0,
            'total_amount' => 88000,
            'balance_due' => 0,
            'status' => 'VOID',
        ]);

        // Prior FY invoice for User A — must be excluded
        Invoice::create([
            'tenant_id' => $tenantA->id,
            'salesperson_id' => $userA->id,
            'customer_id' => $custA->id,
            'invoice_number' => 'INV-A-PREVFY',
            'invoice_date' => $prevFyDate,
            'due_date' => $prevFyDate->copy()->addDays(30),
            'subtotal' => 75000,
            'gst_amount' => 0,
            'total_amount' => 75000,
            'balance_due' => 0,
            'status' => 'PAID',
        ]);

        // User B invoice in same tenant — isolated from User A
        Invoice::create([
            'tenant_id' => $tenantA->id,
            'salesperson_id' => $userB->id,
            'customer_id' => $custA->id,
            'invoice_number' => 'INV-B-APR',
            'invoice_date' => $fyApril,
            'due_date' => $fyApril->copy()->addDays(30),
            'subtotal' => 30000,
            'gst_amount' => 0,
            'total_amount' => 30000,
            'balance_due' => 30000,
            'status' => 'ISSUED',
        ]);
    });

    // Tenant B invoice — isolated from Tenant A
    TenantManager::runAsTenant($tenantB, function () use ($tenantB, $custB, $userTenantB, $fyApril) {
        Invoice::create([
            'tenant_id' => $tenantB->id,
            'salesperson_id' => $userTenantB->id,
            'customer_id' => $custB->id,
            'invoice_number' => 'INV-TB-APR',
            'invoice_date' => $fyApril,
            'due_date' => $fyApril->copy()->addDays(30),
            'subtotal' => 250000,
            'gst_amount' => 0,
            'total_amount' => 250000,
            'balance_due' => 250000,
            'status' => 'ISSUED',
        ]);
    });

    $service = app(DashboardAnalyticsService::class);

    $summaryA = $service->getUserMonthlySalesSummary($tenantA->id, $userA->id);
    expect($summaryA['period_label'])->toBe($expectedPeriodLabel)
        ->and($summaryA['total_sales'])->toBe(100000.0)
        ->and($summaryA['invoice_count'])->toBe(2)
        ->and($summaryA['active_months'])->toBe(2)
        ->and($summaryA['average_monthly_sales'])->toBe(50000.0)
        ->and($summaryA['has_sufficient_data'])->toBeTrue();

    $summaryB = $service->getUserMonthlySalesSummary($tenantA->id, $userB->id);
    expect($summaryB['total_sales'])->toBe(30000.0)
        ->and($summaryB['invoice_count'])->toBe(1)
        ->and($summaryB['average_monthly_sales'])->toBe(30000.0);

    $summaryEmpty = $service->getUserMonthlySalesSummary($tenantA->id, $userEmpty->id);
    expect($summaryEmpty['has_sufficient_data'])->toBeFalse()
        ->and($summaryEmpty['average_monthly_sales'])->toBe(0.0);

    // Cross-tenant query for Tenant B's user against Tenant A must yield 0
    expect($service->getUserMonthlySalesSummary($tenantA->id, $userTenantB->id)['total_sales'])->toBe(0.0);
    expect($service->getUserMonthlySalesSummary($tenantB->id, $userA->id)['total_sales'])->toBe(0.0);

    // Dashboard route assertions for User A vs Empty User
    $this->actingAs($userA)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('My Avg Monthly Sales')
        ->assertSee($expectedPeriodLabel)
        ->assertSee('₹50,000')
        ->assertDontSee('Insufficient data');

    $this->actingAs($userEmpty)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('My Avg Monthly Sales')
        ->assertSee($expectedPeriodLabel)
        ->assertSee('Insufficient data');
});

// ============================================================================
// SECTION 2: Client Cards, Demand Insights, Profitability, Reorder, Logos, Docs
// ============================================================================

test('customers index displays horizontal card metrics without tables and renders initials or private logo', function () {
    Storage::fake('local');
    $tenant = prvCreateTenant('cust-cards');
    $user = prvCreateUser($tenant, 'ADMIN', 'cardsadmin');

    $prod = prvCreateProduct($tenant, ['product_name' => 'Dehydrated Garlic Powder', 'uom' => 'KG']);
    $custWithInitials = prvCreateCustomer($tenant, $user, ['company_name' => 'Alpha Agro Foods']);
    $custWithLogo = prvCreateCustomer($tenant, $user, [
        'company_name' => 'Zeta Spice Mills',
        'logo_path' => "tenants/{$tenant->id}/customer-logos/zeta.png",
    ]);
    Storage::disk('local')->put($custWithLogo->logo_path, 'png-bytes');

    TenantManager::runAsTenant($tenant, function () use ($tenant, $custWithInitials, $prod) {
        [$order, $orderItem] = prvCreateOrderWithItem($tenant, $custWithInitials, $prod, 500, 200);
        prvCreateShipmentForOrderItem($tenant, $order, $orderItem, 300);

        Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $custWithInitials->id,
            'sales_order_id' => $order->id,
            'invoice_number' => 'INV-CARD-001',
            'invoice_date' => Carbon::today()->subDays(40),
            'due_date' => Carbon::today()->subDays(10), // Overdue
            'subtotal' => 60000,
            'gst_amount' => 3000,
            'total_amount' => 63000,
            'amount_received' => 0,
            'balance_due' => 63000,
            'status' => 'ISSUED',
        ]);
        $custWithInitials->update(['total_revenue' => 63000, 'outstanding_amount' => 63000]);
    });

    $resp = $this->actingAs($user)->get(route('customers.index'));
    $resp->assertOk()
        ->assertDontSee('<table', false)
        ->assertSee('Alpha Agro Foods')
        ->assertSee('AL') // Initials
        ->assertSee('Zeta Spice Mills')
        ->assertSee(route('customers.logo', $custWithLogo), false)
        ->assertSee('INV-CARD-001')
        ->assertSee('500')
        ->assertSee('300')
        ->assertSee('200')
        ->assertSee('63,000');
});

test('customers index header KPI reflects live invoice outstanding minus unadjusted advances and notes before recalculateOutstandingAmount', function () {
    $tenant = prvCreateTenant('cust-kpi-live');
    $otherTenant = prvCreateTenant('cust-kpi-other');
    $user = prvCreateUser($tenant, 'ADMIN', 'kpiadmin');
    $otherUser = prvCreateUser($otherTenant, 'ADMIN', 'otherkpiadmin');

    $cust1 = prvCreateCustomer($tenant, $user, [
        'company_name' => 'Live Outstanding Foods',
        'outstanding_amount' => 0.00,
    ]);
    $otherCust = prvCreateCustomer($otherTenant, $otherUser, [
        'company_name' => 'Other Tenant Buyer',
        'outstanding_amount' => 0.00,
    ]);

    TenantManager::runAsTenant($tenant, function () use ($tenant, $cust1) {
        Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $cust1->id,
            'invoice_number' => 'INV-LIVE-19150',
            'invoice_date' => Carbon::today()->subDays(5),
            'due_date' => Carbon::today()->addDays(25),
            'subtotal' => 19150,
            'gst_amount' => 0,
            'total_amount' => 19150,
            'amount_received' => 0,
            'balance_due' => 19150,
            'status' => 'ISSUED',
        ]);
    });

    TenantManager::runAsTenant($otherTenant, function () use ($otherTenant, $otherCust) {
        Invoice::create([
            'tenant_id' => $otherTenant->id,
            'customer_id' => $otherCust->id,
            'invoice_number' => 'INV-OTHER-99999',
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'subtotal' => 50000,
            'gst_amount' => 0,
            'total_amount' => 50000,
            'amount_received' => 0,
            'balance_due' => 50000,
            'status' => 'ISSUED',
        ]);
    });

    // Cached customers.outstanding_amount is still 0.00; header KPI must show 19,150
    $this->actingAs($user)->get(route('customers.index'))
        ->assertOk()
        ->assertSee('19,150')
        ->assertDontSee('50,000')
        ->assertViewHas('metrics', fn (array $metrics) => abs((float) $metrics['total_outstanding'] - 19150.0) < 0.01);

    // Add second customer with invoice (10,000), unadjusted PO advance (4,000 - 1,000 = 3,000),
    // standalone debit note (+500), standalone credit note (-200), and cancelled invoice (excluded)
    $cust2 = prvCreateCustomer($tenant, $user, [
        'company_name' => 'Advance Adjusted Buyer',
        'outstanding_amount' => 0.00,
    ]);
    $prod = prvCreateProduct($tenant);

    TenantManager::runAsTenant($tenant, function () use ($tenant, $cust2, $prod) {
        [$order] = prvCreateOrderWithItem($tenant, $cust2, $prod, 100, 100, [
            'advance_received' => 4000,
        ]);

        PaymentReceipt::create([
            'tenant_id' => $tenant->id,
            'receipt_number' => 'RCPT-ADV-01',
            'sales_order_id' => $order->id,
            'customer_id' => $cust2->id,
            'receipt_date' => Carbon::today(),
            'amount_received' => 1000,
            'payment_mode' => 'ADVANCE_OFFSET',
        ]);

        Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $cust2->id,
            'sales_order_id' => $order->id,
            'invoice_number' => 'INV-LIVE-10000',
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'subtotal' => 10000,
            'gst_amount' => 0,
            'total_amount' => 10000,
            'amount_received' => 0,
            'balance_due' => 10000,
            'status' => 'ISSUED',
        ]);

        Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $cust2->id,
            'invoice_number' => 'INV-LIVE-CANCELLED',
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'subtotal' => 8888,
            'gst_amount' => 0,
            'total_amount' => 8888,
            'amount_received' => 0,
            'balance_due' => 8888,
            'status' => 'CANCELLED',
        ]);

        CreditDebitNote::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $cust2->id,
            'note_type' => 'DEBIT_NOTE',
            'note_number' => 'DN-LIVE-01',
            'note_date' => Carbon::today(),
            'reason' => 'Supplementary / Extra Charges',
            'subtotal' => 500,
            'tax_amount' => 0,
            'total_amount' => 500,
            'status' => 'ISSUED',
        ]);

        CreditDebitNote::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $cust2->id,
            'note_type' => 'CREDIT_NOTE',
            'note_number' => 'CN-LIVE-01',
            'note_date' => Carbon::today(),
            'reason' => 'Post-Sale Discount / Rate Difference',
            'subtotal' => 200,
            'tax_amount' => 0,
            'total_amount' => 200,
            'status' => 'ISSUED',
        ]);
    });

    // Net for cust1 = 19,150; Net for cust2 = 10,000 + 500 - 3,000 - 200 = 7,300; Total = 26,450
    $this->actingAs($user)->get(route('customers.index'))
        ->assertOk()
        ->assertSee('26,450')
        ->assertViewHas('metrics', fn (array $metrics) => abs((float) $metrics['total_outstanding'] - 26450.0) < 0.01);
});

test('customers show computes demand insights and profitability accurately without fabricating missing cost or zero price', function () {
    $tenant = prvCreateTenant('cust-show-analytics');
    $user = prvCreateUser($tenant, 'ADMIN', 'showadmin');
    $customer = prvCreateCustomer($tenant, $user, ['company_name' => 'Analytical Buyer Ltd']);

    $prodProfit = prvCreateProduct($tenant, [
        'product_name' => 'Onion Flakes Grade A',
        'standard_rate' => 150.00,
        'standard_cost' => 120.00, // GP = 30.00, Margin = 20.00%
    ]);
    $prodNoCost = prvCreateProduct($tenant, [
        'product_name' => 'Garlic Granules NoCost',
        'standard_rate' => 200.00,
        'standard_cost' => 0.00, // Missing/zero cost
    ]);
    $prodZeroPrice = prvCreateProduct($tenant, [
        'product_name' => 'Zero Price Sample Mix',
        'standard_rate' => 0.00,
        'standard_cost' => 90.00,
    ]);

    TenantManager::runAsTenant($tenant, function () use ($tenant, $customer, $prodProfit, $prodNoCost, $prodZeroPrice) {
        // Confirmed order: 600 KG ordered, 400 KG shipped -> 200 KG open; with range=12m -> avg 50/mo -> 600/yr
        [$order1, $item1] = prvCreateOrderWithItem($tenant, $customer, $prodProfit, 600, 150, [
            'order_date' => Carbon::today()->subDays(5),
            'status' => 'PARTIALLY_DISPATCHED',
        ]);
        prvCreateShipmentForOrderItem($tenant, $order1, $item1, 400, ['status' => 'DELIVERED']);

        // Cancelled order for same product — must be excluded from demand insights
        prvCreateOrderWithItem($tenant, $customer, $prodProfit, 999, 150, [
            'order_date' => Carbon::today()->subDays(3),
            'status' => 'CANCELLED',
        ]);

        // Confirmed order with missing/zero cost product
        prvCreateOrderWithItem($tenant, $customer, $prodNoCost, 100, 200, [
            'order_date' => Carbon::today()->subDays(4),
            'status' => 'CONFIRMED',
        ]);

        // Confirmed order with 0 selling price (e.g. promo/replacement line)
        prvCreateOrderWithItem($tenant, $customer, $prodZeroPrice, 50, 0.00, [
            'order_date' => Carbon::today()->subDays(2),
            'status' => 'CONFIRMED',
        ]);
    });

    $resp = $this->actingAs($user)->get(route('customers.show', ['customer' => $customer, 'range' => '12m']));
    $resp->assertOk()
        // Demand Insights
        ->assertSee('Product-Wise Demand Insights')
        ->assertSee('600.00 KG')
        ->assertSee('400.00 KG')
        ->assertSee('200.00 KG')
        ->assertSee('50.00 KG/mo')
        ->assertSee('600.00 KG/yr')
        // Profitability: Gross Profit = 150 - 120 = 30.00, Margin = (30 / 150) * 100 = 20.00%
        ->assertSee('₹30.00/KG')
        ->assertSee('20.00% Margin')
        // Safe guards for zero/missing cost and zero price
        ->assertSee('Cost data unavailable')
        ->assertSee('Price unavailable')
        ->assertDontSee('100.00% Margin');
});

test('reorder engine handles partial supplies, cancelled orders, custom threshold, deduplication, and salesperson isolation', function () {
    $tenantA = prvCreateTenant('reorder-a', ['settings' => ['reorder_alert_threshold_pct' => 90]]);
    $tenantB = prvCreateTenant('reorder-b', ['settings' => ['reorder_alert_threshold_pct' => 90]]);

    $salesOwner = prvCreateUser($tenantA, 'SALES', 'owner_rep');
    $unrelatedUser = prvCreateUser($tenantA, 'SALES', 'other_rep');
    $tenantBUser = prvCreateUser($tenantB, 'SALES', 'tb_rep');

    $customerA = prvCreateCustomer($tenantA, $salesOwner, ['company_name' => 'Reorder Ready Client']);
    $productA = prvCreateProduct($tenantA, ['product_name' => 'Toasted Onion Powder', 'standard_rate' => 180.00]);

    // Order 1: 1000 KG ordered, 500 + 360 = 860 KG supplied (86.0%), remaining 140 KG
    // Plus a CANCELLED shipment of 140 KG that must NOT count toward supplied qty!
    [$order1, $item1] = prvCreateOrderWithItem($tenantA, $customerA, $productA, 1000, 180, [
        'salesperson_id' => $salesOwner->id,
        'status' => 'PARTIALLY_DISPATCHED',
    ]);
    prvCreateShipmentForOrderItem($tenantA, $order1, $item1, 500, ['status' => 'DELIVERED']);
    prvCreateShipmentForOrderItem($tenantA, $order1, $item1, 360, ['status' => 'DISPATCHED']);
    prvCreateShipmentForOrderItem($tenantA, $order1, $item1, 140, ['status' => 'CANCELLED']);

    // Cancelled order — must never produce a reorder opportunity
    [$cancelledOrder, $cancelledItem] = prvCreateOrderWithItem($tenantA, $customerA, $productA, 500, 180, [
        'salesperson_id' => $salesOwner->id,
        'status' => 'CANCELLED',
    ]);
    prvCreateShipmentForOrderItem($tenantA, $cancelledOrder, $cancelledItem, 480, ['status' => 'DISPATCHED']);

    // At 90% threshold, 86% does NOT trigger
    $this->actingAs($salesOwner)
        ->post(route('customers.reorder.check', $customerA))
        ->assertRedirect();

    expect(ReorderOpportunity::where('tenant_id', $tenantA->id)->count())->toBe(0);
    expect(Notification::where('tenant_id', $tenantA->id)->count())->toBe(0);

    // Lower tenant threshold to 85% -> now 86% triggers!
    $tenantA->update(['settings' => ['reorder_alert_threshold_pct' => 85]]);

    $this->actingAs($salesOwner)
        ->post(route('customers.reorder.check', $customerA))
        ->assertRedirect()
        ->assertSessionHas('success');

    $opps = ReorderOpportunity::where('tenant_id', $tenantA->id)->get();
    expect($opps)->toHaveCount(1);
    $opp1 = $opps->first();
    expect((float) $opp1->ordered_qty)->toBe(1000.0)
        ->and((float) $opp1->supplied_qty)->toBe(860.0)
        ->and((float) $opp1->remaining_qty)->toBe(140.0)
        ->and((float) $opp1->fulfillment_pct)->toBe(86.0)
        ->and((float) $opp1->threshold_pct)->toBe(85.0)
        ->and($opp1->assigned_user_id)->toBe($salesOwner->id);

    $notifs = Notification::where('tenant_id', $tenantA->id)->where('category', 'REORDER_OPPORTUNITY')->get();
    expect($notifs)->toHaveCount(1);
    expect($notifs->first()->user_id)->toBe($salesOwner->id)
        ->and($notifs->first()->dedup_key)->not->toBeEmpty();

    // Unrelated user in Tenant A & Tenant B user receive zero alerts
    expect(Notification::where('user_id', $unrelatedUser->id)->count())->toBe(0);
    expect(Notification::where('tenant_id', $tenantB->id)->count())->toBe(0);

    // Repeated check must NOT create duplicate opportunities or notifications
    $this->actingAs($salesOwner)
        ->post(route('customers.reorder.check', $customerA))
        ->assertRedirect();

    expect(ReorderOpportunity::where('tenant_id', $tenantA->id)->count())->toBe(1);
    expect(Notification::where('tenant_id', $tenantA->id)->where('category', 'REORDER_OPPORTUNITY')->count())->toBe(1);

    // Genuinely new order #2 reaching 90% (450/500) -> creates 2nd opportunity & 2nd notification
    [$order2, $item2] = prvCreateOrderWithItem($tenantA, $customerA, $productA, 500, 185, [
        'salesperson_id' => $salesOwner->id,
        'status' => 'PARTIALLY_DISPATCHED',
    ]);
    prvCreateShipmentForOrderItem($tenantA, $order2, $item2, 450, ['status' => 'DELIVERED']);

    app(ReorderOpportunityService::class)->evaluateForCustomer($customerA, $tenantA);

    expect(ReorderOpportunity::where('tenant_id', $tenantA->id)->count())->toBe(2);
    expect(Notification::where('tenant_id', $tenantA->id)->where('category', 'REORDER_OPPORTUNITY')->count())->toBe(2);
});

test('client logo upload validates images, stores privately, streams with security headers, and updates cleanly', function () {
    Storage::fake('local');
    Storage::fake('public');

    $tenant = prvCreateTenant('logo-tenant');
    $user = prvCreateUser($tenant, 'ADMIN', 'logoadmin');
    $customer = prvCreateCustomer($tenant, $user);

    // Reject executable / non-image
    $phpFile = UploadedFile::fake()->create('payload.php', 10, 'application/x-php');
    $this->actingAs($user)
        ->post(route('customers.logo.update', $customer), ['logo' => $phpFile])
        ->assertSessionHasErrors('logo');
    expect($customer->fresh()->logo_path)->toBeNull();

    // Accept PNG & stream privately
    $png = UploadedFile::fake()->image('client_logo.png', 100, 100);
    $this->actingAs($user)
        ->post(route('customers.logo.update', $customer), ['logo' => $png])
        ->assertRedirect();

    $firstPath = $customer->fresh()->logo_path;
    expect($firstPath)->toStartWith("tenants/{$tenant->id}/customer-logos/");
    Storage::disk('local')->assertExists($firstPath);
    Storage::disk('public')->assertMissing($firstPath);

    $streamResp = $this->actingAs($user)->get(route('customers.logo', $customer));
    $streamResp->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($streamResp->headers->get('Content-Disposition'))->toContain('inline');

    // Replace with JPG -> deletes old file
    $jpg = UploadedFile::fake()->image('client_logo_v2.jpg', 120, 120);
    $this->actingAs($user)
        ->post(route('customers.logo.update', $customer), ['logo' => $jpg])
        ->assertRedirect();

    $secondPath = $customer->fresh()->logo_path;
    expect($secondPath)->not->toBe($firstPath);
    Storage::disk('local')->assertMissing($firstPath);
    Storage::disk('local')->assertExists($secondPath);

    $this->actingAs($user)
        ->get(route('customers.logo', $customer))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg');
});

test('client private documents support multi-file upload, private disk, preview, download, delete, and block cross-tenant access', function () {
    Storage::fake('local');
    Storage::fake('public');

    $tenantA = prvCreateTenant('docs-a');
    $tenantB = prvCreateTenant('docs-b');
    $userA = prvCreateUser($tenantA, 'ADMIN', 'docs_a');
    $userB = prvCreateUser($tenantB, 'ADMIN', 'docs_b');
    $customerA = prvCreateCustomer($tenantA, $userA);

    $pdf = UploadedFile::fake()->createWithContent('kyc_gst.pdf', prvValidPdfBytes());
    $png = UploadedFile::fake()->image('factory_cert.png', 100, 100);

    $this->actingAs($userA)
        ->post(route('customers.documents.store', $customerA), [
            'title' => 'Buyer Onboarding Pack',
            'document_type' => 'CLIENT_DOC',
            'files' => [$pdf, $png],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $docs = TenantManager::runAsTenant($tenantA, fn () => BusinessDocument::with('activeVersion')
        ->where('customer_id', $customerA->id)
        ->orderBy('id')
        ->get());

    expect($docs)->toHaveCount(2);

    foreach ($docs as $doc) {
        $filePath = $doc->activeVersion->file_path;
        expect($filePath)->toStartWith("documents/{$tenantA->id}/clients/{$customerA->public_id}/");
        Storage::disk('local')->assertExists($filePath);
        Storage::disk('public')->assertMissing($filePath);

        $preview = $this->actingAs($userA)->get(route('documents.preview', $doc));
        $preview->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $download = $this->actingAs($userA)->get(route('documents.download', $doc));
        $download->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        // Cross-tenant access blocked (404 via TenantScope)
        $this->actingAs($userB)->get(route('documents.preview', $doc))->assertNotFound();
        $this->actingAs($userB)->get(route('documents.download', $doc))->assertNotFound();
        $this->actingAs($userB)->post(route('documents.destroy', $doc))->assertNotFound();
    }

    // Cross-tenant upload to Customer A blocked
    $this->actingAs($userB)->post(route('customers.documents.store', $customerA), [
        'files' => [UploadedFile::fake()->image('intrude.png', 50, 50)],
    ])->assertNotFound();

    // Owner deletes first document
    $firstDoc = $docs->first();
    $firstPath = $firstDoc->activeVersion->file_path;
    $this->actingAs($userA)->post(route('documents.destroy', $firstDoc))->assertRedirect();
    Storage::disk('local')->assertMissing($firstPath);
    TenantManager::runAsTenant($tenantA, function () use ($firstDoc) {
        expect(BusinessDocument::find($firstDoc->id))->toBeNull();
    });
});

// ============================================================================
// SECTION 3: Opaque Identifiers & Security (Sec 3 & 11)
// ============================================================================

test('opaque public_id works across all modules while raw numeric IDs, malformed tokens, and cross-tenant tokens are blocked', function () {
    Storage::fake('local');

    $tenantA = prvCreateTenant('opaque-a', ['logo_url' => 'logos/opaque-a-logo.png']);
    $tenantB = prvCreateTenant('opaque-b');
    Storage::disk('local')->put('logos/opaque-a-logo.png', 'png-content');

    $adminA = prvCreateUser($tenantA, 'ADMIN', 'op_admin_a');
    $adminB = prvCreateUser($tenantB, 'ADMIN', 'op_admin_b');

    $customerA = prvCreateCustomer($tenantA, $adminA);
    $productA = prvCreateProduct($tenantA);

    [$quotationA, $orderA, $invoiceA, $cdnA, $shipmentA, $transporterA, $vendorA, $sampleA, $docA] = TenantManager::runAsTenant(
        $tenantA,
        function () use ($tenantA, $adminA, $customerA, $productA): array {
            $quotation = Quotation::create([
                'tenant_id' => $tenantA->id,
                'salesperson_id' => $adminA->id,
                'customer_id' => $customerA->id,
                'quotation_number' => 'QUO-OP-001',
                'quotation_date' => Carbon::today(),
                'valid_until' => Carbon::today()->addDays(14),
                'recipient_company' => $customerA->company_name,
                'subtotal' => 10000,
                'tax_rate' => 5.00,
                'gst_rate' => 5.00,
                'tax_amount' => 500,
                'total_amount' => 10500,
                'status' => 'SENT',
            ]);
            QuotationItem::create([
                'tenant_id' => $tenantA->id,
                'quotation_id' => $quotation->id,
                'product_id' => $productA->id,
                'quantity' => 100,
                'uom' => 'KG',
                'rate' => 100,
                'amount' => 10000,
            ]);

            [$order, $orderItem] = prvCreateOrderWithItem($tenantA, $customerA, $productA, 100, 100);

            $transporter = Transporter::create([
                'tenant_id' => $tenantA->id,
                'transporter_code' => 'TRN-OP-01',
                'transporter_name' => 'Opaque Logistics',
                'is_active' => true,
            ]);

            $lrPath = "documents/{$tenantA->id}/lr_opaque.pdf";
            Storage::disk('local')->put($lrPath, prvValidPdfBytes());

            [$shipment] = prvCreateShipmentForOrderItem($tenantA, $order, $orderItem, 50, [
                'transporter_id' => $transporter->id,
                'transporter' => $transporter->transporter_name,
                'proof_document_url' => $lrPath,
            ]);

            $invoice = Invoice::create([
                'tenant_id' => $tenantA->id,
                'salesperson_id' => $adminA->id,
                'customer_id' => $customerA->id,
                'sales_order_id' => $order->id,
                'commercial_shipment_id' => $shipment->id,
                'invoice_number' => 'INV-OP-001',
                'invoice_date' => Carbon::today(),
                'due_date' => Carbon::today()->addDays(30),
                'material_subtotal' => 5000,
                'subtotal' => 5000,
                'gst_amount' => 250,
                'total_amount' => 5250,
                'balance_due' => 5250,
                'status' => 'ISSUED',
            ]);

            $cdn = CreditDebitNote::create([
                'tenant_id' => $tenantA->id,
                'customer_id' => $customerA->id,
                'invoice_id' => $invoice->id,
                'note_type' => 'CREDIT_NOTE',
                'note_number' => 'CN-OP-001',
                'note_date' => Carbon::today(),
                'reason' => 'Rate Difference',
                'subtotal' => 500,
                'tax_amount' => 25,
                'total_amount' => 525,
                'status' => 'ISSUED',
            ]);

            $vendor = Vendor::create([
                'tenant_id' => $tenantA->id,
                'vendor_code' => 'VEN-OP-01',
                'company_name' => 'Opaque Raw Agro',
                'is_active' => true,
            ]);

            $sample = Sample::create([
                'tenant_id' => $tenantA->id,
                'sample_number' => 'SMP-OP-01',
                'customer_id' => $customerA->id,
                'product_id' => $productA->id,
                'quantity' => 2.5,
                'uom' => 'KG',
                'delivery_status' => 'IN_TRANSIT',
            ]);

            $docPath = "documents/{$tenantA->id}/doc_opaque.pdf";
            Storage::disk('local')->put($docPath, prvValidPdfBytes());
            $doc = BusinessDocument::create([
                'tenant_id' => $tenantA->id,
                'document_type' => 'PO',
                'document_number' => 'PO-OP-001',
                'document_date' => Carbon::today(),
                'customer_id' => $customerA->id,
                'total_amount' => 10000,
                'status' => 'VERIFIED',
                'current_version' => 1,
            ]);
            DocumentVersion::create([
                'tenant_id' => $tenantA->id,
                'document_id' => $doc->id,
                'version_number' => 1,
                'file_path' => $docPath,
                'file_name' => 'po_opaque.pdf',
                'file_size' => 64,
                'mime_type' => 'application/pdf',
                'is_active' => true,
            ]);

            return [$quotation, $order, $invoice, $cdn, $shipment, $transporter, $vendor, $sample, $doc];
        }
    );

    // 1. Valid public_id works for all 12 resources
    $this->actingAs($adminA)->get(route('customers.show', $customerA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('products.show', $productA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('quotations.show', $quotationA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('orders.revisions', $orderA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('invoices.pdf', $invoiceA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('credit-debit-notes.show', $cdnA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('shipments.lr', $shipmentA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('transporters.show', $transporterA->public_id))->assertOk();
    $this->actingAs($adminA)->post(route('vendors.update', $vendorA->public_id), ['company_name' => 'Opaque Raw Agro Updated'])->assertRedirect();
    $this->actingAs($adminA)->post(route('samples.status', $sampleA->public_id), ['delivery_status' => 'DELIVERED'])->assertRedirect();
    $this->actingAs($adminA)->get(route('documents.show', $docA->public_id))->assertOk();
    $this->actingAs($adminA)->get(route('tenants.logo', $tenantA->public_id))->assertOk();

    // 2. Raw numeric IDs and malformed tokens return 404
    $this->actingAs($adminA)->get('/customers/1')->assertNotFound();
    $this->actingAs($adminA)->get("/customers/{$customerA->id}")->assertNotFound();
    $this->actingAs($adminA)->get('/products/1')->assertNotFound();
    $this->actingAs($adminA)->get("/products/{$productA->id}")->assertNotFound();
    $this->actingAs($adminA)->get('/shipments/1/lr')->assertNotFound();
    $this->actingAs($adminA)->get("/shipments/{$shipmentA->id}/lr")->assertNotFound();
    $this->actingAs($adminA)->get('/transporters/1')->assertNotFound();
    $this->actingAs($adminA)->get("/transporters/{$transporterA->id}")->assertNotFound();
    $this->actingAs($adminA)->get('/invoices/1/pdf')->assertNotFound();
    $this->actingAs($adminA)->get("/invoices/{$invoiceA->id}/pdf")->assertNotFound();
    $this->actingAs($adminA)->get('/customers/invalid-id!')->assertNotFound();
    $this->actingAs($adminA)->get('/products/invalid-id!')->assertNotFound();
    $this->actingAs($adminA)->get('/documents/1')->assertNotFound();
    $this->actingAs($adminA)->get('/tenants/1/logo')->assertNotFound();

    // 3. Cross-tenant valid public_id returns 404 (403 on tenants.logo policy)
    $this->actingAs($adminB)->get(route('customers.show', $customerA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('products.show', $productA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('quotations.show', $quotationA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('orders.revisions', $orderA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('invoices.pdf', $invoiceA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('credit-debit-notes.show', $cdnA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('shipments.lr', $shipmentA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('transporters.show', $transporterA->public_id))->assertNotFound();
    $this->actingAs($adminB)->post(route('vendors.update', $vendorA->public_id), ['company_name' => 'Hack'])->assertNotFound();
    $this->actingAs($adminB)->post(route('samples.status', $sampleA->public_id), ['delivery_status' => 'DELIVERED'])->assertNotFound();
    $this->actingAs($adminB)->get(route('documents.show', $docA->public_id))->assertNotFound();
    $this->actingAs($adminB)->get(route('tenants.logo', $tenantA->public_id))->assertForbidden();
});

test('non-admin roles are blocked from admin routes and search/assistant preserve tenant isolation with opaque URLs', function () {
    $tenantA = prvCreateTenant('sec-rbac-a');
    $tenantB = prvCreateTenant('sec-rbac-b');

    $adminA = prvCreateUser($tenantA, 'ADMIN', 'rbac_admin');
    $salesA = prvCreateUser($tenantA, 'SALES', 'rbac_sales');
    $viewerA = prvCreateUser($tenantA, 'VIEWER', 'rbac_viewer');

    $custA = prvCreateCustomer($tenantA, $salesA, ['company_name' => 'Mahuva Dehydrates Alpha']);
    $prodA = prvCreateProduct($tenantA, ['product_name' => 'Alpha Garlic Flakes']);
    $custB = prvCreateCustomer($tenantB, null, ['company_name' => 'Secret Competitor Beta']);

    // Unauthenticated redirected to login
    $this->get(route('organization.settings'))->assertRedirect(route('login'));
    $this->post(route('cache.clear'))->assertRedirect(route('login'));

    // VIEWER and SALES blocked (403) from admin routes
    foreach ([$viewerA, $salesA] as $nonAdmin) {
        $this->actingAs($nonAdmin)->get(route('organization.settings'))->assertForbidden();
        $this->actingAs($nonAdmin)->post(route('organization.settings.update'), ['name' => 'Hijack'])->assertForbidden();
        $this->actingAs($nonAdmin)->post(route('cache.clear'))->assertForbidden();
    }

    // VIEWER blocked (403) from unauthorized writes
    $this->actingAs($viewerA)->post(route('customers.store'), ['company_name' => 'Blocked'])->assertForbidden();
    $this->actingAs($viewerA)->post(route('products.store'), ['product_name' => 'Blocked'])->assertForbidden();
    $this->actingAs($viewerA)->post(route('transporters.store'), ['transporter_name' => 'Blocked'])->assertForbidden();

    // SearchController preserves tenant isolation and emits opaque URLs
    $searchResp = $this->actingAs($adminA)->getJson(route('search', ['q' => 'Mahuva']));
    $searchResp->assertOk();
    $results = $searchResp->json('results');
    expect($results)->not->toBeEmpty();
    expect($results[0]['url'])->toContain($custA->public_id)
        ->and($results[0]['url'])->not->toEndWith('/'.$custA->id);

    $crossSearch = $this->actingAs($adminA)->getJson(route('search', ['q' => 'Secret Competitor Beta']));
    $crossSearch->assertOk()->assertJsonCount(0, 'results');

    // AssistantController preserves tenant isolation
    $assistantA = $this->actingAs($adminA)->postJson(route('assistant.query'), [
        'query' => 'What is the status of Mahuva Dehydrates Alpha?',
    ]);
    $assistantA->assertOk();
    expect(json_encode($assistantA->json()))->toContain('Mahuva Dehydrates Alpha');

    $assistantCross = $this->actingAs($adminA)->postJson(route('assistant.query'), [
        'query' => 'Tell me about Secret Competitor Beta',
    ]);
    $assistantCross->assertOk();
    expect(json_encode($assistantCross->json()))->not->toContain('Secret Competitor Beta');
});

// ============================================================================
// SECTION 4: Client & Transport Ledgers (Sec 7)
// ============================================================================

test('client ledger computes opening, running, closing balances, excludes ADVANCE_OFFSET double counting, and exports CSV', function () {
    $tenant = prvCreateTenant('client-ledger');
    $user = prvCreateUser($tenant, 'ACCOUNTS', 'ledger_acc');
    $customer = prvCreateCustomer($tenant, $user, ['company_name' => 'Ledger Client Pvt Ltd']);

    $lastMonth = Carbon::now()->subMonthNoOverflow()->startOfMonth()->addDays(5);
    $thisMonthStart = Carbon::now()->startOfMonth();

    TenantManager::runAsTenant($tenant, function () use ($tenant, $customer, $lastMonth, $thisMonthStart) {
        // Prior month: Invoice 10,000 - Payment 4,000 => Opening Balance for current month = 6,000.00
        $oldInv = Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-OLD-01',
            'invoice_date' => $lastMonth,
            'due_date' => $lastMonth->copy()->addDays(30),
            'subtotal' => 10000,
            'gst_amount' => 0,
            'total_amount' => 10000,
            'amount_received' => 4000,
            'balance_due' => 6000,
            'status' => 'PART_PAID',
        ]);
        PaymentReceipt::create([
            'tenant_id' => $tenant->id,
            'receipt_number' => 'RCP-OLD-01',
            'invoice_id' => $oldInv->id,
            'customer_id' => $customer->id,
            'receipt_date' => $lastMonth->copy()->addDays(2),
            'amount_received' => 4000,
            'payment_mode' => 'NEFT',
        ]);

        // Current month:
        // 1) Invoice +20,000 (running: 26,000)
        $currInv = Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-CUR-01',
            'invoice_date' => $thisMonthStart->copy()->addDays(1),
            'due_date' => $thisMonthStart->copy()->addDays(31),
            'subtotal' => 20000,
            'gst_amount' => 0,
            'total_amount' => 20000,
            'amount_received' => 5000,
            'balance_due' => 15000,
            'status' => 'PART_PAID',
        ]);

        // 2) Debit Note +2,000 (running: 28,000)
        CreditDebitNote::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_id' => $currInv->id,
            'note_type' => 'DEBIT_NOTE',
            'note_number' => 'DN-CUR-01',
            'note_date' => $thisMonthStart->copy()->addDays(2),
            'reason' => 'Freight Surcharge',
            'subtotal' => 2000,
            'tax_amount' => 0,
            'total_amount' => 2000,
            'status' => 'ISSUED',
        ]);

        // 3) Real PO Advance / Cash Receipt -5,000 (running: 23,000)
        PaymentReceipt::create([
            'tenant_id' => $tenant->id,
            'receipt_number' => 'ADV-CUR-01',
            'customer_id' => $customer->id,
            'receipt_type' => 'PO_ADVANCE',
            'receipt_date' => $thisMonthStart->copy()->addDays(3),
            'amount_received' => 5000,
            'payment_mode' => 'RTGS',
        ]);

        // 4) Internal ADVANCE_OFFSET row of 5,000 — MUST BE EXCLUDED from ledger credits!
        PaymentReceipt::create([
            'tenant_id' => $tenant->id,
            'receipt_number' => 'ADJ-CUR-01',
            'invoice_id' => $currInv->id,
            'customer_id' => $customer->id,
            'receipt_type' => 'PO_ADVANCE',
            'receipt_date' => $thisMonthStart->copy()->addDays(4),
            'amount_received' => 5000,
            'payment_mode' => 'ADVANCE_OFFSET',
        ]);

        // 5) Credit Note -1,500 (running: 21,500)
        CreditDebitNote::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_id' => $currInv->id,
            'note_type' => 'CREDIT_NOTE',
            'note_number' => 'CN-CUR-01',
            'note_date' => $thisMonthStart->copy()->addDays(5),
            'reason' => 'Quality Rebate',
            'subtotal' => 1500,
            'tax_amount' => 0,
            'total_amount' => 1500,
            'status' => 'ISSUED',
        ]);

        // 6) Cancelled invoice — must be excluded
        Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-CANC-01',
            'invoice_date' => $thisMonthStart->copy()->addDays(6),
            'due_date' => $thisMonthStart->copy()->addDays(36),
            'subtotal' => 50000,
            'gst_amount' => 0,
            'total_amount' => 50000,
            'balance_due' => 0,
            'status' => 'CANCELLED',
        ]);
    });

    $monthParam = Carbon::now()->format('Y-m');
    $resp = $this->actingAs($user)->get(route('customers.ledger', [
        'customer' => $customer,
        'period' => 'monthly',
        'month' => $monthParam,
    ]));

    $resp->assertOk()
        ->assertDontSee('<table', false)
        ->assertViewHas('opening_balance', 6000.0)
        ->assertViewHas('total_debits', 22000.0)
        ->assertViewHas('total_credits', 6500.0)
        ->assertViewHas('closing_balance', 21500.0)
        ->assertSee('INV-CUR-01')
        ->assertSee('DN-CUR-01')
        ->assertSee('ADV-CUR-01')
        ->assertSee('CN-CUR-01')
        ->assertDontSee('ADJ-CUR-01')
        ->assertDontSee('INV-CANC-01');

    // Yearly filter includes both months: opening 0, debits 32,000, credits 10,500, closing 21,500
    // (Unless current month is January and lastMonth was prior year — guard cleanly!)
    if ($lastMonth->year === Carbon::now()->year) {
        $this->actingAs($user)->get(route('customers.ledger', [
            'customer' => $customer,
            'period' => 'yearly',
            'year' => Carbon::now()->year,
        ]))
            ->assertOk()
            ->assertViewHas('opening_balance', 0.0)
            ->assertViewHas('total_debits', 32000.0)
            ->assertViewHas('total_credits', 10500.0)
            ->assertViewHas('closing_balance', 21500.0);
    }

    // CSV export
    $csvResp = $this->actingAs($user)->get(route('customers.ledger.export', [
        'customer' => $customer,
        'period' => 'monthly',
        'month' => $monthParam,
    ]));
    $csvResp->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($csvResp->headers->get('Content-Type'))->toContain('text/csv');

    $csv = $csvResp->streamedContent();
    expect($csv)->toContain('OPENING_BALANCE')
        ->and($csv)->toContain('6000.00')
        ->and($csv)->toContain('INV-CUR-01')
        ->and($csv)->toContain('CLOSING_BALANCE')
        ->and($csv)->toContain('21500.00')
        ->and($csv)->not->toContain('ADJ-CUR-01');
});

test('transport ledger tracks opening balance, freight debits, payments/adjustments, filters, and CSV export', function () {
    $tenant = prvCreateTenant('transporter-ledger');
    $user = prvCreateUser($tenant, 'ACCOUNTS', 'trn_acc');
    $customer = prvCreateCustomer($tenant, $user);
    $product = prvCreateProduct($tenant);
    [$order, $orderItem] = prvCreateOrderWithItem($tenant, $customer, $product, 500, 100);

    $transporter = TenantManager::runAsTenant($tenant, fn () => Transporter::create([
        'tenant_id' => $tenant->id,
        'transporter_code' => 'TRN-LDG-01',
        'transporter_name' => 'Patel Freight Movers',
        'opening_balance' => 1000.00,
        'is_active' => true,
    ]));

    $lastMonth = Carbon::now()->subMonthNoOverflow()->startOfMonth()->addDays(4);
    $thisMonthStart = Carbon::now()->startOfMonth();

    // Prior month shipment (+2,000) -> monthly opening = 1,000 + 2,000 = 3,000
    prvCreateShipmentForOrderItem($tenant, $order, $orderItem, 100, [
        'transporter_id' => $transporter->id,
        'transporter' => $transporter->transporter_name,
        'shipment_date' => $lastMonth,
        'lr_number' => 'LR-OLD-901',
        'freight_payment_type' => 'PAID',
        'freight_amount' => 2000.00,
        'status' => 'DELIVERED',
    ]);

    // Current month active shipment (+5,000)
    [$currShipment] = prvCreateShipmentForOrderItem($tenant, $order, $orderItem, 100, [
        'transporter_id' => $transporter->id,
        'transporter' => $transporter->transporter_name,
        'shipment_date' => $thisMonthStart->copy()->addDays(1),
        'lr_number' => 'LR-CUR-902',
        'freight_payment_type' => 'PAID',
        'freight_amount' => 5000.00,
        'status' => 'DISPATCHED',
    ]);

    // Cancelled shipment (+9,000) — must be excluded from freight debits
    prvCreateShipmentForOrderItem($tenant, $order, $orderItem, 50, [
        'transporter_id' => $transporter->id,
        'transporter' => $transporter->transporter_name,
        'shipment_date' => $thisMonthStart->copy()->addDays(2),
        'lr_number' => 'LR-CANC-903',
        'freight_payment_type' => 'PAID',
        'freight_amount' => 9000.00,
        'status' => 'CANCELLED',
    ]);

    // Record PAYMENT (-2,500) and ADJUSTMENT (-500) via HTTP using opaque shipment public_id
    $this->actingAs($user)
        ->post(route('transporters.payments.store', $transporter), [
            'entry_type' => 'PAYMENT',
            'payment_date' => $thisMonthStart->copy()->addDays(3)->toDateString(),
            'amount' => 2500.00,
            'payment_mode' => 'NEFT',
            'reference_number' => 'NEFT-TRN-01',
            'commercial_shipment_id' => $currShipment->public_id,
            'notes' => 'Part freight settlement',
        ])
        ->assertRedirect(route('transporters.ledger', $transporter));

    $this->actingAs($user)
        ->post(route('transporters.payments.store', $transporter), [
            'entry_type' => 'ADJUSTMENT',
            'payment_date' => $thisMonthStart->copy()->addDays(4)->toDateString(),
            'amount' => 500.00,
            'payment_mode' => 'ADJUSTMENT',
            'reference_number' => 'ADJ-TRN-02',
            'notes' => 'Detention waiver',
        ])
        ->assertRedirect(route('transporters.ledger', $transporter));

    $monthParam = Carbon::now()->format('Y-m');
    $resp = $this->actingAs($user)->get(route('transporters.ledger', [
        'transporter' => $transporter,
        'period' => 'monthly',
        'month' => $monthParam,
    ]));

    // Opening = 3,000; Freight = 5,000; Paid/Adj = 3,000; Closing = 5,000
    $resp->assertOk()
        ->assertDontSee('<table', false)
        ->assertViewHas('openingBalance', 3000.0)
        ->assertViewHas('totalFreight', 5000.0)
        ->assertViewHas('totalPaid', 3000.0)
        ->assertViewHas('closingBalance', 5000.0)
        ->assertSee('LR-CUR-902')
        ->assertSee('NEFT-TRN-01')
        ->assertSee('ADJ-TRN-02')
        ->assertDontSee('LR-CANC-903');

    // Yearly filter check
    if ($lastMonth->year === Carbon::now()->year) {
        $this->actingAs($user)->get(route('transporters.ledger', [
            'transporter' => $transporter,
            'period' => 'yearly',
            'year' => Carbon::now()->year,
        ]))
            ->assertOk()
            ->assertViewHas('openingBalance', 1000.0)
            ->assertViewHas('totalFreight', 7000.0)
            ->assertViewHas('totalPaid', 3000.0)
            ->assertViewHas('closingBalance', 5000.0);
    }

    // CSV export
    $csvResp = $this->actingAs($user)->get(route('transporters.ledger.export', [
        'transporter' => $transporter,
        'period' => 'monthly',
        'month' => $monthParam,
    ]));
    $csvResp->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($csvResp->headers->get('Content-Type'))->toContain('text/csv');

    $csv = $csvResp->streamedContent();
    expect($csv)->toContain('OPENING_BALANCE')
        ->and($csv)->toContain('FREIGHT')
        ->and($csv)->toContain('LR-CUR-902')
        ->and($csv)->toContain('PAYMENT')
        ->and($csv)->toContain('ADJUSTMENT')
        ->and($csv)->toContain('CLOSING_BALANCE')
        ->and($csv)->toContain('5000.00')
        ->and($csv)->not->toContain('LR-CANC-903');
});

// ============================================================================
// SECTION 5: Transporters, Shipments, Private LR Streaming & Tracking Removal
// ============================================================================

test('transporter directory, operating hub, filters, transporter profile filters, and shipment invoice links work cleanly', function () {
    $tenant = prvCreateTenant('trn-dir', [
        'name' => 'Vertix Dehydrates Pvt Ltd',
        'city' => 'Mahuva',
        'state' => 'Gujarat',
    ]);
    $user = prvCreateUser($tenant, 'DISPATCH', 'dispatch_usr');

    // Create transporters via POST
    $this->actingAs($user)->post(route('transporters.store'), [
        'transporter_name' => 'Western Highway Express',
        'city' => 'Rajkot',
        'state' => 'Gujarat',
        'operating_areas' => 'Gujarat, Maharashtra',
        'vehicle_types' => '32ft Container',
    ])->assertRedirect(route('transporters.index'));

    $this->actingAs($user)->post(route('transporters.store'), [
        'transporter_name' => 'Deccan Cargo Carriers',
        'city' => 'Pune',
        'state' => 'Maharashtra',
        'operating_areas' => 'Maharashtra, Karnataka',
    ])->assertRedirect(route('transporters.index'));

    // Directory displays Operating Hub and search/city filters
    $this->actingAs($user)->get(route('transporters.index'))
        ->assertOk()
        ->assertDontSee('<table', false)
        ->assertSee('Operating Hub: Vertix Dehydrates Pvt Ltd')
        ->assertSee('Mahuva, Gujarat')
        ->assertSee('Western Highway Express')
        ->assertSee('Deccan Cargo Carriers');

    $this->actingAs($user)->get(route('transporters.index', ['search' => 'Western', 'city' => 'Rajkot']))
        ->assertOk()
        ->assertSee('Western Highway Express')
        ->assertDontSee('Deccan Cargo Carriers');

    $western = TenantManager::runAsTenant($tenant, fn () => Transporter::where('transporter_name', 'Western Highway Express')->firstOrFail());

    // Set up shipments across 2 clients, 2 dates, 2 statuses
    $cust1 = prvCreateCustomer($tenant, $user, ['company_name' => 'Client One Foods']);
    $cust2 = prvCreateCustomer($tenant, $user, ['company_name' => 'Client Two Spices']);
    $prod = prvCreateProduct($tenant);
    [$ord1, $item1] = prvCreateOrderWithItem($tenant, $cust1, $prod, 500, 100);
    [$ord2, $item2] = prvCreateOrderWithItem($tenant, $cust2, $prod, 500, 100);

    [$shpInvoiced] = prvCreateShipmentForOrderItem($tenant, $ord1, $item1, 200, [
        'transporter_id' => $western->id,
        'transporter' => $western->transporter_name,
        'lr_number' => 'LR-INV-101',
        'shipment_date' => '2026-08-10',
        'status' => 'DELIVERED',
    ]);
    [$shpUninvoiced] = prvCreateShipmentForOrderItem($tenant, $ord2, $item2, 150, [
        'transporter_id' => $western->id,
        'transporter' => $western->transporter_name,
        'lr_number' => 'LR-UNINV-202',
        'shipment_date' => '2026-09-15',
        'status' => 'IN_TRANSIT',
    ]);

    TenantManager::runAsTenant($tenant, function () use ($tenant, $cust1, $ord1, $shpInvoiced) {
        Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $cust1->id,
            'sales_order_id' => $ord1->id,
            'commercial_shipment_id' => $shpInvoiced->id,
            'invoice_number' => 'INV-LINKED-777',
            'invoice_date' => '2026-08-11',
            'due_date' => '2026-09-10',
            'subtotal' => 20000,
            'gst_amount' => 1000,
            'total_amount' => 21000,
            'balance_due' => 21000,
            'status' => 'ISSUED',
        ]);
    });

    // Transporter profile filters: Client, Date-range, Status
    $this->actingAs($user)->get(route('transporters.show', [
        'transporter' => $western,
        'customer_id' => $cust1->public_id,
        'from' => '2026-08-01',
        'to' => '2026-08-31',
        'status' => 'DELIVERED',
    ]))
        ->assertOk()
        ->assertDontSee('<table', false)
        ->assertSee('LR-INV-101')
        ->assertDontSee('LR-UNINV-202');

    // Shipments card shows real linked invoice OR "Not Invoiced Yet"
    $shipIndexResp = $this->actingAs($user)->get(route('shipments.index'));
    $shipIndexResp->assertOk()
        ->assertDontSee('<table', false)
        ->assertSee('INV-LINKED-777')
        ->assertSee('Not Invoiced Yet');
});

test('shipments LR endpoint streams PDF from local and PNG from b2 privately with security headers and zero /storage exposure', function () {
    Storage::fake('local');
    Storage::fake('b2');
    Storage::fake('public');

    $tenantA = prvCreateTenant('lr-a');
    $tenantB = prvCreateTenant('lr-b');
    $userA = prvCreateUser($tenantA, 'DISPATCH', 'lr_user_a');
    $userB = prvCreateUser($tenantB, 'DISPATCH', 'lr_user_b');

    $custA = prvCreateCustomer($tenantA, $userA);
    $prodA = prvCreateProduct($tenantA);
    [$ordA, $itemA] = prvCreateOrderWithItem($tenantA, $custA, $prodA, 500, 120);

    // 1. PDF LR on 'local' private disk
    $pdfPath = "documents/{$tenantA->id}/lr_local_101.pdf";
    Storage::disk('local')->put($pdfPath, prvValidPdfBytes());
    [$shpPdf] = prvCreateShipmentForOrderItem($tenantA, $ordA, $itemA, 100, [
        'lr_number' => 'LR-PDF-101',
        'proof_document_url' => $pdfPath,
    ]);

    // 2. PNG LR on 'b2' private disk
    Config::set('filesystems.default', 'b2');
    Config::set('filesystems.disks.b2.key', 'test_b2_key');
    $pngUpload = prvValidPngUpload('lr_b2_202.png');
    $pngPath = "documents/{$tenantA->id}/lr_b2_202.png";
    Storage::disk('b2')->put($pngPath, file_get_contents($pngUpload->getRealPath()));
    [$shpPng] = prvCreateShipmentForOrderItem($tenantA, $ordA, $itemA, 100, [
        'lr_number' => 'LR-PNG-202',
        'proof_document_url' => $pngPath,
    ]);

    // Stream PDF from local
    $pdfResp = $this->actingAs($userA)->get(route('shipments.lr', $shpPdf));
    $pdfResp->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($pdfResp->headers->get('Content-Disposition'))->toContain('inline');

    // Stream PNG from b2
    $pngResp = $this->actingAs($userA)->get(route('shipments.lr', $shpPng));
    $pngResp->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($pngResp->headers->get('Content-Disposition'))->toContain('inline');

    // Cross-tenant & unauthenticated blocked
    $this->actingAs($userB)->get(route('shipments.lr', $shpPdf))->assertNotFound();
    $this->actingAs($userB)->get(route('shipments.lr', $shpPng))->assertNotFound();
    auth()->logout();
    $this->get(route('shipments.lr', $shpPdf))->assertRedirect(route('login'));

    // Views use opaque LR route and never expose /storage/
    $shipmentsHtml = $this->actingAs($userA)->get(route('shipments.index'))->assertOk()->getContent();
    expect($shipmentsHtml)->toContain(route('shipments.lr', $shpPdf))
        ->and($shipmentsHtml)->not->toContain('/storage/'.$pdfPath)
        ->and($shipmentsHtml)->not->toContain('/storage/'.$pngPath);
});

test('transporter live tracking service, routes, and UI references are completely removed', function () {
    $tenant = prvCreateTenant('no-tracking');
    $user = prvCreateUser($tenant, 'ADMIN', 'notrack_admin');
    $cust = prvCreateCustomer($tenant, $user);
    $prod = prvCreateProduct($tenant);
    [$ord, $item] = prvCreateOrderWithItem($tenant, $cust, $prod, 100, 100);
    [$shp] = prvCreateShipmentForOrderItem($tenant, $ord, $item, 50, ['status' => 'IN_TRANSIT']);

    expect(class_exists('App\\Services\\TransporterTrackingService'))->toBeFalse();

    $this->actingAs($user)->get("/shipments/{$shp->public_id}/live-tracking")->assertNotFound();
    $this->actingAs($user)->get('/shipments/1/live-tracking')->assertNotFound();
    $this->actingAs($user)->get('/api/transporter/tracking')->assertNotFound();

    foreach ([
        route('dashboard'),
        route('shipments.index'),
        route('invoices.index'),
        route('customers.show', $cust),
    ] as $url) {
        $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
        expect($html)->not->toContain('openLiveTracking')
            ->and($html)->not->toContain('trackConsignment');
    }
});

// ============================================================================
// SECTION 6: Products Edit Modal & GST 0% Persistence (Sec 10.1)
// ============================================================================

test('product GST 0% persists cleanly across product update, views, quotations, conversion, invoices, and CDN API', function () {
    Storage::fake('local');

    $tenant = prvCreateTenant('gst-zero');
    $user = prvCreateUser($tenant, 'ADMIN', 'gst_admin');
    $customer = prvCreateCustomer($tenant, $user, ['company_name' => 'Nil GST Export Buyer']);
    $product = prvCreateProduct($tenant, [
        'product_name' => 'Fresh Raw Onion Grade A',
        'hsn_code' => '07031010',
        'standard_rate' => 40.00,
        'tax_rate_percent' => 5.00,
    ]);

    // 1. Update 5% -> 0%
    $this->actingAs($user)->post(route('products.update', $product), [
        'product_name' => $product->product_name,
        'product_code' => $product->product_code,
        'category_id' => $product->category_id,
        'hsn_code' => '07031010',
        'standard_rate' => 40.00,
        'tax_rate_percent' => '0',
    ])->assertRedirect();

    $product->refresh();
    expect((string) $product->tax_rate_percent)->toBe('0.00');

    // products.index & products.show display 0% and retain '0.00' in edit modal JSON
    $indexHtml = $this->actingAs($user)->get(route('products.index'))->assertOk()->getContent();
    $decodedIndexHtml = html_entity_decode(str_replace('\u0022', '"', $indexHtml), ENT_QUOTES, 'UTF-8');
    expect($indexHtml)->toContain('0%')
        ->and($decodedIndexHtml)->toContain('"tax_rate_percent":"0.00"');

    $showResp = $this->actingAs($user)->get(route('products.show', $product))->assertOk();
    $showResp->assertDontSee('copiedFeedback = false', false)
        ->assertSee('productDossierApp(', false);
    $showHtml = $showResp->getContent();
    $decodedShowHtml = html_entity_decode(str_replace('\u0022', '"', $showHtml), ENT_QUOTES, 'UTF-8');
    expect($showHtml)->toContain('0%')
        ->and($decodedShowHtml)->toContain('"tax_rate_percent":"0.00"');
    if (preg_match('/x-data="(productDossierApp\([^"]*\))"/', $showHtml, $xDataMatch)) {
        expect($xDataMatch[1])->not->toContain('=>');
    } else {
        test()->fail('Expected x-data="productDossierApp(...)" attribute on product show page.');
    }

    // 2. Quotation store & convert with 0% GST product (without overriding gst_rate -> must NOT fall back to 5%)
    $this->actingAs($user)->post(route('quotations.store'), [
        'customer_id' => $customer->public_id,
        'recipient_company' => $customer->company_name,
        'items' => [
            [
                'product_id' => $product->public_id,
                'quantity' => 100,
                'rate' => 40,
            ],
        ],
    ])->assertRedirect();

    $quotation = TenantManager::runAsTenant($tenant, fn () => Quotation::latest('id')->firstOrFail());
    expect((float) $quotation->subtotal)->toBe(4000.0)
        ->and((float) $quotation->gst_rate)->toBe(0.0)
        ->and((float) $quotation->tax_amount)->toBe(0.0)
        ->and((float) $quotation->total_amount)->toBe(4000.0);

    // Convert quotation -> SalesOrder preserves 0% tax
    $this->actingAs($user)->post(route('quotations.convert', $quotation))->assertRedirect(route('orders.index'));
    $order = TenantManager::runAsTenant($tenant, fn () => SalesOrder::latest('id')->firstOrFail());
    expect((float) $order->subtotal)->toBe(4000.0)
        ->and((float) $order->tax_amount)->toBe(0.0)
        ->and((float) $order->total_amount)->toBe(4000.0);

    // 3. Invoice store & update with gst_rate = 0
    $this->actingAs($user)->post(route('invoices.store'), [
        'customer_id' => $customer->public_id,
        'sales_order_id' => $order->public_id,
        'invoice_number' => 'INV-NIL-001',
        'invoice_date' => Carbon::today()->toDateString(),
        'material_subtotal' => 2000.00,
        'freight_amount' => 500.00,
        'other_charges' => 100.00,
        'gst_rate' => '0',
        'items' => [
            [
                'product_id' => $product->public_id,
                'order_id' => $order->public_id,
                'quantity' => 50,
                'rate' => 40,
            ],
        ],
    ])->assertRedirect(route('invoices.index'));

    $invoice = TenantManager::runAsTenant($tenant, fn () => Invoice::where('invoice_number', 'INV-NIL-001')->firstOrFail());
    expect((float) $invoice->subtotal)->toBe(2600.0)
        ->and((float) $invoice->gst_amount)->toBe(0.0)
        ->and((float) $invoice->total_amount)->toBe(2600.0);

    // Update invoice keeping gst_rate = 0
    $this->actingAs($user)->post(route('invoices.update', $invoice), [
        'invoice_number' => 'INV-NIL-001',
        'invoice_date' => Carbon::today()->toDateString(),
        'material_subtotal' => 3000.00,
        'freight_amount' => 200.00,
        'other_charges' => 0.00,
        'gst_rate' => '0',
    ])->assertRedirect(route('invoices.index'));

    $invoice->refresh();
    expect((float) $invoice->subtotal)->toBe(3200.0)
        ->and((float) $invoice->gst_amount)->toBe(0.0)
        ->and((float) $invoice->total_amount)->toBe(3200.0);

    // api.invoices.details returns tax_rate_percent: 0 (not 5)
    $apiResp = $this->actingAs($user)->getJson(route('api.invoices.details', $invoice));
    $apiResp->assertOk();
    expect((float) $apiResp->json('items.0.tax_rate_percent'))->toBe(0.0);

    // 4. Updating 0% -> 5% and 12% -> 18% works cleanly
    $this->actingAs($user)->post(route('products.update', $product), [
        'product_name' => $product->product_name,
        'product_code' => $product->product_code,
        'tax_rate_percent' => '5',
    ])->assertRedirect();
    expect((string) $product->fresh()->tax_rate_percent)->toBe('5.00');

    $this->actingAs($user)->post(route('products.update', $product), [
        'product_name' => $product->product_name,
        'product_code' => $product->product_code,
        'tax_rate_percent' => '12',
    ])->assertRedirect();
    expect((string) $product->fresh()->tax_rate_percent)->toBe('12.00');

    $this->actingAs($user)->post(route('products.update', $product), [
        'product_name' => $product->product_name,
        'product_code' => $product->product_code,
        'tax_rate_percent' => '18',
    ])->assertRedirect();
    expect((string) $product->fresh()->tax_rate_percent)->toBe('18.00');
});
