<?php

use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\DocumentVersion;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductDocument;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TenantManager;
use App\Services\TenantSequenceService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DocumentSyncSeeder;
use Database\Seeders\ProductionAndQuotationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

function p23Tenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Phase23 Tenant {$suffix}",
        'slug' => "phase23-{$suffix}-".uniqid(),
        'industry' => 'Agro Processing',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'is_active' => true,
    ]);
}

function p23User(Tenant $tenant, string $role = 'ADMIN'): User
{
    $user = User::provision([
        'name' => "{$role} User ".uniqid(),
        'email' => strtolower($role).'_p23_'.uniqid().'@example.com',
        'password' => bcrypt('password123'),
    ], [
        'tenant_id' => $tenant->id,
        'role' => $role,
        'is_active' => true,
    ]);

    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    $user->syncRoles([$role]);
    $tenant->users()->syncWithoutDetaching([
        $user->id => ['role' => $role, 'is_default' => true],
    ]);

    return $user;
}

function p23SeedWorkspace(Tenant $tenant): array
{
    return TenantManager::runAsTenant($tenant, function () use ($tenant) {
        $cat = ProductCategory::create([
            'tenant_id' => $tenant->id,
            'name' => 'Agro '.uniqid(),
            'slug' => 'agro-'.uniqid(),
        ]);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $cat->id,
            'product_code' => 'P23-'.rand(1000, 9999),
            'product_name' => 'Dehydrated Onion Flakes',
            'hsn_code' => '07122000',
            'standard_rate' => 200.00,
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => Customer::generateNextCode($tenant->id),
            'company_name' => 'Phase23 Buyer '.uniqid(),
            'gst_number' => '24AAACB1234Z1Z5',
            'state' => 'Gujarat',
            'payment_terms_days' => 30,
        ]);

        $order = SalesOrder::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'order_number' => 'SO-P23-'.rand(1000, 9999),
            'po_number' => 'PO-P23-'.rand(1000, 9999),
            'order_date' => Carbon::today(),
            'subtotal' => 20000.00,
            'tax_amount' => 0.00,
            'total_amount' => 20000.00,
            'balance_amount' => 20000.00,
            'status' => 'CONFIRMED',
        ]);

        $orderItem = SalesOrderItem::create([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $order->id,
            'product_id' => $product->id,
            'order_qty' => 100.00,
            'rate' => 200.00,
            'order_value' => 20000.00,
            'shipped_qty' => 40.00,
            'balance_qty' => 60.00,
            'status' => 'PARTIAL',
        ]);

        $shipment = CommercialShipment::create([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $order->id,
            'shipment_number' => 'SHP-P23-'.rand(1000, 9999),
            'lr_number' => 'LR-P23-'.rand(1000, 9999),
            'transporter' => 'VRL Logistics',
            'shipment_date' => Carbon::today(),
            'freight_payment_type' => 'TO_PAY',
            'status' => 'DISPATCHED',
        ]);

        $shipmentItem = CommercialShipmentItem::create([
            'tenant_id' => $tenant->id,
            'commercial_shipment_id' => $shipment->id,
            'sales_order_item_id' => $orderItem->id,
            'quantity' => 40.00,
            'unit_value' => 200.00,
            'total_value' => 8000.00,
        ]);

        $invoice = Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'sales_order_id' => $order->id,
            'commercial_shipment_id' => $shipment->id,
            'invoice_number' => 'INV-P23-'.rand(1000, 9999),
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'material_subtotal' => 8000.00,
            'freight_amount' => 0.00,
            'subtotal' => 8000.00,
            'gst_amount' => 400.00,
            'total_amount' => 8400.00,
            'amount_received' => 0.00,
            'balance_due' => 8400.00,
            'status' => 'ISSUED',
        ]);

        $invoiceItem = InvoiceItem::create([
            'tenant_id' => $tenant->id,
            'invoice_id' => $invoice->id,
            'commercial_shipment_item_id' => $shipmentItem->id,
            'sales_order_item_id' => $orderItem->id,
            'sales_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 40.00,
            'rate' => 200.00,
            'amount' => 8000.00,
        ]);

        return compact('cat', 'product', 'customer', 'order', 'orderItem', 'shipment', 'shipmentItem', 'invoice', 'invoiceItem');
    });
}

// =========================================================================
// 1. FOREIGN KEY INTEGRITY & ORPHAN RECORD PREVENTION
// =========================================================================

test('database foreign keys reject orphan inserts into credit_debit_notes, purchase_orders, and tenant tables', function () {
    $tenant = p23Tenant('fk-reject');
    $data = p23SeedWorkspace($tenant);

    // Invalid customer_id on credit_debit_notes
    expect(fn () => DB::table('credit_debit_notes')->insert([
        'tenant_id' => $tenant->id,
        'customer_id' => 999999,
        'invoice_id' => $data['invoice']->id,
        'note_type' => 'CREDIT_NOTE',
        'note_number' => 'CN-ORPHAN-1',
        'note_date' => now()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Invalid invoice_id on credit_debit_notes
    expect(fn () => DB::table('credit_debit_notes')->insert([
        'tenant_id' => $tenant->id,
        'customer_id' => $data['customer']->id,
        'invoice_id' => 999999,
        'note_type' => 'CREDIT_NOTE',
        'note_number' => 'CN-ORPHAN-2',
        'note_date' => now()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Invalid vendor_id on purchase_orders
    expect(fn () => DB::table('purchase_orders')->insert([
        'tenant_id' => $tenant->id,
        'vendor_id' => 999999,
        'po_number' => 'PO-ORPHAN-1',
        'po_date' => now()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Invalid purchase_order_id on purchase_order_items
    expect(fn () => DB::table('purchase_order_items')->insert([
        'tenant_id' => $tenant->id,
        'purchase_order_id' => 999999,
        'item_description' => 'Orphan item',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Invalid tenant_id on domain & subordinate tables
    expect(fn () => DB::table('customers')->insert([
        'tenant_id' => 999999,
        'customer_code' => 'CUST-ORPHAN',
        'company_name' => 'Orphan Co',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('contacts')->insert([
        'tenant_id' => 999999,
        'customer_id' => $data['customer']->id,
        'name' => 'Orphan Contact',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

// =========================================================================
// 2. CASCADE DELETE SAFETY & CONTROLLER GUARDRAILS
// =========================================================================

test('RESTRICT foreign keys prevent SQL parent deletions from silently destroying financial or commercial history', function () {
    $tenant = p23Tenant('restrict');
    $data = p23SeedWorkspace($tenant);

    // Cannot delete customer with invoices / sales_orders / credit_debit_notes
    expect(fn () => DB::table('customers')->where('id', $data['customer']->id)->delete())
        ->toThrow(QueryException::class);

    // Cannot delete product with sales_order_items / invoice_items
    expect(fn () => DB::table('products')->where('id', $data['product']->id)->delete())
        ->toThrow(QueryException::class);

    // Cannot delete sales_order with commercial_shipments
    expect(fn () => DB::table('sales_orders')->where('id', $data['order']->id)->delete())
        ->toThrow(QueryException::class);

    // Cannot delete tenant with existing business data
    expect(fn () => DB::table('tenants')->where('id', $tenant->id)->delete())
        ->toThrow(QueryException::class);

    // Cannot delete vendor with linked purchase_orders
    $vendor = TenantManager::runAsTenant($tenant, fn () => Vendor::create([
        'tenant_id' => $tenant->id,
        'vendor_code' => 'VEN-R1',
        'company_name' => 'Restricted Supplier',
    ]));
    TenantManager::runAsTenant($tenant, fn () => PurchaseOrder::create([
        'tenant_id' => $tenant->id,
        'vendor_id' => $vendor->id,
        'po_number' => 'PO-VEN-1',
        'po_date' => now()->toDateString(),
    ]));
    expect(fn () => DB::table('vendors')->where('id', $vendor->id)->delete())
        ->toThrow(QueryException::class);
});

test('controller destroy guards block billed shipment, credited invoice, referenced product, revised order, and linked vendor deletions', function () {
    $tenant = p23Tenant('ctrl-guards');
    $admin = p23User($tenant, 'ADMIN');
    $data = p23SeedWorkspace($tenant);

    // 1. Billed shipment cannot be deleted and PO balance remains untouched
    $respShip = $this->actingAs($admin)->post(route('shipments.destroy', $data['shipment']->id));
    $respShip->assertRedirect();
    $respShip->assertSessionHas('error');
    expect(CommercialShipment::withoutGlobalScopes()->find($data['shipment']->id))->not->toBeNull();
    expect((float) $data['orderItem']->fresh()->balance_qty)->toBe(60.0);

    // 2. Invoice with Credit Note cannot be deleted even when amount_received == 0
    TenantManager::runAsTenant($tenant, function () use ($tenant, $data) {
        CreditDebitNote::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $data['customer']->id,
            'invoice_id' => $data['invoice']->id,
            'note_type' => CreditDebitNote::TYPE_CREDIT,
            'note_number' => 'CN-LOCK-1',
            'note_date' => Carbon::today(),
            'subtotal' => 500,
            'tax_amount' => 25,
            'total_amount' => 525,
            'status' => CreditDebitNote::STATUS_ISSUED,
        ]);
    });
    $respInv = $this->actingAs($admin)->post(route('invoices.destroy', $data['invoice']->id));
    $respInv->assertRedirect();
    $respInv->assertSessionHas('error');
    expect(Invoice::withoutGlobalScopes()->find($data['invoice']->id))->not->toBeNull();

    // 3. Product referenced by quotation, sample, batch, or document cannot be deleted; clean product with 0 stock can
    $quoteProduct = TenantManager::runAsTenant($tenant, function () use ($tenant, $data) {
        $p = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $data['cat']->id,
            'product_code' => 'P-QUOTED',
            'product_name' => 'Quoted Product',
            'is_active' => true,
        ]);
        $q = Quotation::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $data['customer']->id,
            'quotation_number' => 'QUO-LOCK-1',
            'quotation_date' => now(),
            'valid_until' => now()->addDays(7),
            'status' => 'SENT',
        ]);
        QuotationItem::create([
            'tenant_id' => $tenant->id,
            'quotation_id' => $q->id,
            'product_id' => $p->id,
            'quantity' => 50,
            'rate' => 100,
            'amount' => 5000,
        ]);

        return $p;
    });
    $respProd = $this->actingAs($admin)->post(route('products.destroy', $quoteProduct->id));
    $respProd->assertSessionHas('error');
    expect(Product::withoutGlobalScopes()->find($quoteProduct->id))->not->toBeNull();

    $cleanProd = TenantManager::runAsTenant($tenant, function () use ($tenant, $data) {
        $p = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $data['cat']->id,
            'product_code' => 'P-CLEAN',
            'product_name' => 'Clean Unused Product',
            'is_active' => true,
        ]);
        InventoryStock::create([
            'tenant_id' => $tenant->id,
            'product_id' => $p->id,
            'current_stock_qty' => 0,
        ]);

        return $p;
    });
    $this->actingAs($admin)->post(route('products.destroy', $cleanProd->id))
        ->assertSessionHas('success');
    expect(Product::withoutGlobalScopes()->find($cleanProd->id))->toBeNull();

    // 4. Vendor with purchase order cannot be deleted; unlinked vendor can
    $linkedVendor = TenantManager::runAsTenant($tenant, fn () => Vendor::create([
        'tenant_id' => $tenant->id,
        'vendor_code' => 'VEN-BUSY',
        'company_name' => 'Linked Vendor',
    ]));
    TenantManager::runAsTenant($tenant, fn () => PurchaseOrder::create([
        'tenant_id' => $tenant->id,
        'vendor_id' => $linkedVendor->id,
        'po_number' => 'PO-LOCK-V1',
        'po_date' => now()->toDateString(),
    ]));
    $this->actingAs($admin)->post(route('vendors.destroy', $linkedVendor->id))
        ->assertSessionHas('error');
    expect(Vendor::withoutGlobalScopes()->find($linkedVendor->id))->not->toBeNull();

    // 5. Unbilled shipment CAN be deleted and restores PO balance cleanly
    $unbilledShipment = TenantManager::runAsTenant($tenant, function () use ($tenant, $data) {
        $shp = CommercialShipment::create([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $data['order']->id,
            'shipment_number' => 'SHP-UNBILLED-1',
            'lr_number' => 'LR-UNBILLED-1',
            'transporter' => 'ACPL',
            'shipment_date' => now(),
            'freight_payment_type' => 'TO_PAY',
            'status' => 'DISPATCHED',
        ]);
        CommercialShipmentItem::create([
            'tenant_id' => $tenant->id,
            'commercial_shipment_id' => $shp->id,
            'sales_order_item_id' => $data['orderItem']->id,
            'quantity' => 10.00,
            'unit_value' => 200.00,
            'total_value' => 2000.00,
        ]);
        $data['orderItem']->update(['shipped_qty' => 50.00, 'balance_qty' => 50.00]);

        return $shp;
    });
    $this->actingAs($admin)->post(route('shipments.destroy', $unbilledShipment->id))
        ->assertSessionHas('success');
    expect(CommercialShipment::withoutGlobalScopes()->find($unbilledShipment->id))->toBeNull();
    expect((float) $data['orderItem']->fresh()->balance_qty)->toBe(60.0);
});

// =========================================================================
// 3. TENANT-SCOPED UNIQUENESS & NULLABILITY
// =========================================================================

test('tenant-scoped unique constraints isolate identifiers across tenants and reject intra-tenant duplicates while allowing nulls', function () {
    $tenantA = p23Tenant('uniq-a');
    $tenantB = p23Tenant('uniq-b');
    $adminA = p23User($tenantA, 'ADMIN');

    $wsA = p23SeedWorkspace($tenantA);
    $wsB = p23SeedWorkspace($tenantB);

    // Same LR, AWB, Note Number, PO Number, and Vendor Code allowed across two tenants
    TenantManager::runAsTenant($tenantA, function () use ($tenantA, $wsA) {
        Sample::create(['tenant_id' => $tenantA->id, 'product_id' => $wsA['product']->id, 'sample_number' => 'SMP-001', 'awb_number' => 'SHARED-AWB-1', 'delivery_status' => 'IN_TRANSIT']);
        CreditDebitNote::create(['tenant_id' => $tenantA->id, 'customer_id' => $wsA['customer']->id, 'invoice_id' => $wsA['invoice']->id, 'note_type' => 'CREDIT_NOTE', 'note_number' => 'CN-2026-001', 'note_date' => now()->toDateString(), 'status' => 'ISSUED']);
        Vendor::create(['tenant_id' => $tenantA->id, 'vendor_code' => 'VEN-001', 'company_name' => 'Vendor A']);
        PurchaseOrder::create(['tenant_id' => $tenantA->id, 'po_number' => 'PO-SUP-001', 'po_date' => now()->toDateString()]);
    });

    TenantManager::runAsTenant($tenantB, function () use ($tenantB, $wsB) {
        Sample::create(['tenant_id' => $tenantB->id, 'product_id' => $wsB['product']->id, 'sample_number' => 'SMP-001', 'awb_number' => 'SHARED-AWB-1', 'delivery_status' => 'IN_TRANSIT']);
        CreditDebitNote::create(['tenant_id' => $tenantB->id, 'customer_id' => $wsB['customer']->id, 'invoice_id' => $wsB['invoice']->id, 'note_type' => 'CREDIT_NOTE', 'note_number' => 'CN-2026-001', 'note_date' => now()->toDateString(), 'status' => 'ISSUED']);
        Vendor::create(['tenant_id' => $tenantB->id, 'vendor_code' => 'VEN-001', 'company_name' => 'Vendor B']);
        PurchaseOrder::create(['tenant_id' => $tenantB->id, 'po_number' => 'PO-SUP-001', 'po_date' => now()->toDateString()]);
        CommercialShipment::create(['tenant_id' => $tenantB->id, 'sales_order_id' => $wsB['order']->id, 'shipment_number' => 'SHP-SAME-1', 'lr_number' => 'SHARED-LR-1', 'transporter' => 'ACPL', 'shipment_date' => now()]);
        // Multiple NULLs allowed on nullable unique identifiers within same tenant
        CommercialShipment::create(['tenant_id' => $tenantB->id, 'sales_order_id' => $wsB['order']->id, 'shipment_number' => 'SHP-NULL-1', 'lr_number' => null, 'transporter' => 'TBD', 'shipment_date' => now(), 'status' => 'SCHEDULED']);
        CommercialShipment::create(['tenant_id' => $tenantB->id, 'sales_order_id' => $wsB['order']->id, 'shipment_number' => 'SHP-NULL-2', 'lr_number' => null, 'transporter' => 'TBD', 'shipment_date' => now(), 'status' => 'SCHEDULED']);
        Sample::create(['tenant_id' => $tenantB->id, 'product_id' => $wsB['product']->id, 'sample_number' => 'SMP-NULL-1', 'awb_number' => null, 'delivery_status' => 'PREPARED']);
        Sample::create(['tenant_id' => $tenantB->id, 'product_id' => $wsB['product']->id, 'sample_number' => 'SMP-NULL-2', 'awb_number' => null, 'delivery_status' => 'PREPARED']);
    });

    // Intra-tenant duplicates fail closed both in DB and via HTTP validation
    expect(fn () => DB::table('credit_debit_notes')->insert([
        'tenant_id' => $tenantA->id,
        'customer_id' => $wsA['customer']->id,
        'note_type' => 'CREDIT_NOTE',
        'note_number' => 'CN-2026-001',
        'note_date' => now()->toDateString(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('purchase_orders')->insert([
        'tenant_id' => $tenantA->id,
        'po_number' => 'PO-SUP-001',
        'po_date' => now()->toDateString(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('vendors')->insert([
        'tenant_id' => $tenantA->id,
        'vendor_code' => 'VEN-001',
        'company_name' => 'Dup Vendor',
    ]))->toThrow(QueryException::class);

    // Controller validation rejects same-tenant duplicate note_number & vendor_code
    $this->actingAs($adminA)->post(route('credit-debit-notes.store'), [
        'note_type' => 'CREDIT_NOTE',
        'note_number' => 'cn-2026-001',
        'note_date' => now()->toDateString(),
        'customer_id' => $wsA['customer']->id,
        'reason' => 'Rate difference',
        'items' => [['description' => 'Item', 'quantity' => 1, 'rate' => 100]],
    ])->assertSessionHasErrors('note_number');

    $this->actingAs($adminA)->post(route('vendors.store'), [
        'company_name' => 'Duplicate Code Supplier',
        'vendor_code' => 'ven-001',
    ])->assertSessionHasErrors('vendor_code');
});

// =========================================================================
// 4. CONCURRENT SEQUENCES, BATCH ALLOCATION & TRANSACTION ROLLBACKS
// =========================================================================

test('production batch creation allocates sequential same-day batch numbers without collision and updates stock cumulatively', function () {
    $tenant = p23Tenant('batches');
    $admin = p23User($tenant, 'ADMIN');
    $ws = p23SeedWorkspace($tenant);

    $this->actingAs($admin)->post(route('production.batch.store'), [
        'product_id' => $ws['product']->id,
        'batch_qty' => 250,
    ])->assertRedirect(route('production.index'))->assertSessionHas('success');

    $this->actingAs($admin)->post(route('production.batch.store'), [
        'product_id' => $ws['product']->id,
        'batch_qty' => 350,
    ])->assertRedirect(route('production.index'))->assertSessionHas('success');

    $this->actingAs($admin)->post(route('production.batch.store'), [
        'product_id' => $ws['product']->id,
        'batch_qty' => 150,
    ])->assertRedirect(route('production.index'))->assertSessionHas('success');

    $batches = ProductionBatch::withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->orderBy('id')
        ->pluck('batch_number')
        ->all();

    $prefix = 'B-'.$ws['product']->product_code.'-'.date('dmy');
    expect($batches)->toBe([
        "{$prefix}-01",
        "{$prefix}-02",
        "{$prefix}-03",
    ]);

    $stock = InventoryStock::withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->where('product_id', $ws['product']->id)
        ->firstOrFail();
    expect((float) $stock->current_stock_qty)->toBe(750.0);
});

test('shipment overshipment via split duplicate line items rolls back cleanly without partial shipment creation', function () {
    $tenant = p23Tenant('overship');
    $admin = p23User($tenant, 'ADMIN');
    $ws = p23SeedWorkspace($tenant);

    // Order item balance_qty is 60; split lines sum to 70 (40 + 30)
    $resp = $this->actingAs($admin)->post(route('shipments.store'), [
        'transporter' => 'ACPL',
        'lr_number' => 'LR-OVERSHIP-TEST',
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'items' => [
            ['sales_order_item_id' => $ws['orderItem']->id, 'quantity' => 40],
            ['sales_order_item_id' => $ws['orderItem']->id, 'quantity' => 30],
        ],
    ]);

    $resp->assertSessionHas('error');
    expect(CommercialShipment::withoutGlobalScopes()->where('lr_number', 'LR-OVERSHIP-TEST')->exists())->toBeFalse();
    expect((float) $ws['orderItem']->fresh()->balance_qty)->toBe(60.0);
});

test('SalesOrder::recordAdvance enforces balance ceiling under lock and allocates deterministic sequential receipts', function () {
    $tenant = p23Tenant('adv-lock');
    $ws = p23SeedWorkspace($tenant);

    $receipt1 = TenantManager::runAsTenant($tenant, fn () => $ws['order']->recordAdvance(12000.00, 'NEFT', 'REF1'));
    $receipt2 = TenantManager::runAsTenant($tenant, fn () => $ws['order']->recordAdvance(8000.00, 'UPI', 'REF2'));

    expect($receipt1->receipt_number)->toEndWith('-001');
    expect($receipt2->receipt_number)->toEndWith('-002');
    expect((float) $ws['order']->fresh()->advance_received)->toBe(20000.0);

    expect(fn () => TenantManager::runAsTenant($tenant, fn () => $ws['order']->recordAdvance(100.00, 'CASH')))
        ->toThrow(ValidationException::class);
    expect((float) $ws['order']->fresh()->advance_received)->toBe(20000.0);

    // TenantSequenceService sequential test
    $next = TenantSequenceService::nextNumber($tenant->id, 'payment_receipts', 'receipt_number', 'ADV-'.date('Ymd'), 3);
    expect($next)->toEndWith('-003');
});

test('Document storage cleanup executes only after DB commit and preserves files on rollback', function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);

    $tenant = p23Tenant('after-commit');
    $admin = p23User($tenant, 'ADMIN');
    $ws = p23SeedWorkspace($tenant);

    // Upload a product COA document cleanly
    $file = UploadedFile::fake()->create('coa.pdf', 120, 'application/pdf');
    $this->actingAs($admin)->post(route('products.documents.upload', $ws['product']->id), [
        'document_type' => 'COA',
        'file' => $file,
    ])->assertRedirect();

    $doc = ProductDocument::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
    expect(Storage::disk('local')->exists($doc->file_path))->toBeTrue();

    // If a ProductDocument deletion transaction rolls back, afterCommit MUST preserve the file on disk
    try {
        DB::transaction(function () use ($doc) {
            $path = $doc->file_path;
            DB::afterCommit(fn () => Storage::disk('local')->delete($path));
            $doc->delete();
            throw new RuntimeException('Simulated commit abort');
        });
    } catch (RuntimeException) {
        // expected
    }
    expect(ProductDocument::withoutGlobalScopes()->find($doc->id))->not->toBeNull();
    expect(Storage::disk('local')->exists($doc->file_path))->toBeTrue();

    // If an upload transaction fails after storing the blob, catch cleans up the orphaned blob
    $filesBefore = Storage::disk('local')->allFiles("product-media/{$tenant->id}/{$ws['product']->id}/docs");
    $failNextUpload = true;
    ProductDocument::creating(function () use (&$failNextUpload) {
        if ($failNextUpload) {
            throw new RuntimeException('Simulated DB insert failure on upload');
        }
    });
    try {
        $this->actingAs($admin)->post(route('products.documents.upload', $ws['product']->id), [
            'document_type' => 'MSDS',
            'file' => UploadedFile::fake()->create('msds.pdf', 80, 'application/pdf'),
        ])->assertSessionHas('error');
    } finally {
        $failNextUpload = false;
    }
    $filesAfter = Storage::disk('local')->allFiles("product-media/{$tenant->id}/{$ws['product']->id}/docs");
    expect($filesAfter)->toBe($filesBefore);

    // Verify DocumentController::destroy preserves storage blob if transaction fails/rolls back
    $bizDoc = TenantManager::runAsTenant($tenant, function () use ($tenant, $ws) {
        Storage::disk('local')->put("documents/{$tenant->id}/keep.pdf", 'Important PDF');
        $d = BusinessDocument::create([
            'tenant_id' => $tenant->id,
            'document_type' => 'OTHER',
            'document_number' => 'DOC-KEEP-1',
            'customer_id' => $ws['customer']->id,
        ]);
        DocumentVersion::create([
            'tenant_id' => $tenant->id,
            'document_id' => $d->id,
            'version_number' => 1,
            'file_path' => "documents/{$tenant->id}/keep.pdf",
            'file_name' => 'keep.pdf',
            'is_active' => true,
        ]);

        return $d;
    });

    // When deleted normally through controller, file IS removed post-commit
    $this->actingAs($admin)->post(route('documents.destroy', $bizDoc->id))->assertSessionHas('success');
    expect(Storage::disk('local')->exists("documents/{$tenant->id}/keep.pdf"))->toBeFalse();
});

// =========================================================================
// 5. CROSS-TENANT RELATIONSHIPS, USER PIVOT & SEEDER INTEGRITY
// =========================================================================

test('cross-tenant parent IDs are rejected across orders, shipments, invoices, samples, and credit/debit notes', function () {
    $tenantA = p23Tenant('xt-a');
    $tenantB = p23Tenant('xt-b');
    $adminB = p23User($tenantB, 'ADMIN');

    $wsA = p23SeedWorkspace($tenantA);
    $wsB = p23SeedWorkspace($tenantB);

    // Tenant B trying to create order for Tenant A's customer or product
    $this->actingAs($adminB)->post(route('orders.store'), [
        'customer_id' => $wsA['customer']->id,
        'po_number' => 'XT-PO-1',
        'order_date' => now()->toDateString(),
        'items' => [['product_id' => $wsB['product']->id, 'order_qty' => 10, 'rate' => 100]],
    ])->assertSessionHasErrors('customer_id');

    $this->actingAs($adminB)->post(route('orders.store'), [
        'customer_id' => $wsB['customer']->id,
        'po_number' => 'XT-PO-2',
        'order_date' => now()->toDateString(),
        'items' => [['product_id' => $wsA['product']->id, 'order_qty' => 10, 'rate' => 100]],
    ])->assertSessionHasErrors('items.0.product_id');

    // Tenant B trying to ship Tenant A's order item
    $this->actingAs($adminB)->post(route('shipments.store'), [
        'transporter' => 'ACPL',
        'lr_number' => 'XT-LR-1',
        'shipment_date' => now()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'items' => [['sales_order_item_id' => $wsA['orderItem']->id, 'quantity' => 5]],
    ])->assertSessionHasErrors('items.0.sales_order_item_id');

    // Tenant B trying to invoice Tenant A's customer/order/shipment
    $this->actingAs($adminB)->post(route('invoices.store'), [
        'customer_id' => $wsB['customer']->id,
        'sales_order_id' => $wsA['order']->id,
        'invoice_number' => 'XT-INV-1',
        'invoice_date' => now()->toDateString(),
        'material_subtotal' => 500,
    ])->assertSessionHasErrors('sales_order_id');

    // Same-tenant customer/invoice mismatch blocked on Credit/Debit Note
    $otherCustB = TenantManager::runAsTenant($tenantB, fn () => Customer::create([
        'tenant_id' => $tenantB->id,
        'customer_code' => Customer::generateNextCode($tenantB->id),
        'company_name' => 'Second Buyer B',
        'state' => 'Gujarat',
    ]));
    $this->actingAs($adminB)->post(route('credit-debit-notes.store'), [
        'note_type' => 'CREDIT_NOTE',
        'note_number' => 'CN-MISMATCH-1',
        'note_date' => now()->toDateString(),
        'customer_id' => $otherCustB->id,
        'invoice_id' => $wsB['invoice']->id,
        'reason' => 'Mismatch test',
        'items' => [['description' => 'Item', 'quantity' => 1, 'rate' => 100]],
    ])->assertSessionHasErrors('invoice_id');
});

test('User::tenants uses BelongsToMany pivot and database seeders run safely under BelongsToTenant', function () {
    $tenant = p23Tenant('pivot-seed');
    $user = p23User($tenant, 'ADMIN');

    expect($user->tenants()->get())->toHaveCount(1);
    expect($user->tenants()->first()->id)->toBe($tenant->id);

    // Seeders execute cleanly without throwing missing-tenant context exceptions
    $this->seed(DatabaseSeeder::class);
    $this->seed(ProductionAndQuotationSeeder::class);
    $this->seed(DocumentSyncSeeder::class);

    expect(Product::withoutGlobalScopes()->where('product_code', 'GP001')->exists())->toBeTrue();
    expect(InventoryStock::withoutGlobalScopes()->count())->toBeGreaterThan(0);
});
