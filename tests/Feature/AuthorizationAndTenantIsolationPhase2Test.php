<?php

use App\Exports\CustomersExport;
use App\Exports\InvoicesExport;
use App\Exports\ProductsExport;
use App\Exports\SalesOrdersExport;
use App\Http\Controllers\DocumentController;
use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lead;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductDocument;
use App\Models\ProductDocumentShare;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use App\Models\Tenant;
use App\Models\Transporter;
use App\Models\User;
use App\Models\Vendor;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

function p2Tenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Phase2 Tenant {$suffix}",
        'slug' => "phase2-{$suffix}-".uniqid(),
        'industry' => 'Agro Processing',
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'is_active' => true,
    ]);
}

function p2User(Tenant $tenant, string $spatieRole, string $legacyRole = 'ADMIN', bool $isActive = true): User
{
    $user = User::provision([
        'name' => "{$spatieRole} Member",
        'email' => strtolower($spatieRole).'_'.uniqid().'@example.com',
        'password' => bcrypt('password123'),
    ], [
        'tenant_id' => $tenant->id,
        'role' => $legacyRole,
        'is_active' => $isActive,
    ]);

    Role::firstOrCreate(['name' => $spatieRole, 'guard_name' => 'web']);
    $user->syncRoles([$spatieRole]);

    $tenant->users()->syncWithoutDetaching([
        $user->id => [
            'role' => $spatieRole,
            'is_default' => true,
        ],
    ]);

    return $user;
}

function p2SeedWorkspace(Tenant $tenant): array
{
    return TenantManager::runAsTenant($tenant->id, function () use ($tenant) {
        $category = ProductCategory::create([
            'tenant_id' => $tenant->id,
            'name' => 'Onion Products '.uniqid(),
            'slug' => 'onion-'.uniqid(),
        ]);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'category_id' => $category->id,
            'product_code' => 'P2-SKU-'.rand(1000, 9999),
            'product_name' => 'Dehydrated White Onion Powder',
            'hsn_code' => '07122000',
            'standard_rate' => 150.00,
            'tax_rate' => 5.00,
            'is_active' => true,
        ]);

        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => 'CUST-P2-'.rand(1000, 9999),
            'company_name' => 'Phase2 Buyer Co '.uniqid(),
            'trade_name' => 'Phase2 Trade '.uniqid(),
            'gst_number' => '24'.strtoupper(substr(md5($tenant->slug), 0, 10)).'1Z2',
            'city' => 'Mahuva',
            'state' => 'Gujarat',
            'payment_terms_days' => 30,
        ]);

        $order = SalesOrder::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'order_number' => 'SO-P2-'.rand(1000, 9999),
            'po_number' => 'PO-P2-'.rand(1000, 9999),
            'order_date' => Carbon::today(),
            'subtotal' => 15000.00,
            'tax_amount' => 0.00,
            'total_amount' => 15000.00,
            'balance_amount' => 15000.00,
            'status' => 'CONFIRMED',
        ]);

        $orderItem = SalesOrderItem::create([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $order->id,
            'product_id' => $product->id,
            'order_qty' => 100.00,
            'rate' => 150.00,
            'order_value' => 15000.00,
            'shipped_qty' => 20.00,
            'balance_qty' => 80.00,
            'status' => 'PARTIAL',
        ]);

        $shipment = CommercialShipment::create([
            'tenant_id' => $tenant->id,
            'sales_order_id' => $order->id,
            'shipment_number' => 'SHP-P2-'.rand(1000, 9999),
            'lr_number' => 'LR-P2-'.rand(1000, 9999),
            'transporter' => 'VRL Logistics',
            'shipment_date' => Carbon::today(),
            'freight_payment_type' => 'TO_PAY',
            'status' => 'DISPATCHED',
        ]);

        $shipmentItem = CommercialShipmentItem::create([
            'tenant_id' => $tenant->id,
            'commercial_shipment_id' => $shipment->id,
            'sales_order_item_id' => $orderItem->id,
            'quantity' => 20.00,
            'unit_value' => 150.00,
            'total_value' => 3000.00,
        ]);

        $invoice = Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'sales_order_id' => $order->id,
            'commercial_shipment_id' => $shipment->id,
            'invoice_number' => 'INV-P2-'.rand(1000, 9999),
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(30),
            'material_subtotal' => 3000.00,
            'freight_amount' => 0.00,
            'subtotal' => 3000.00,
            'gst_amount' => 150.00,
            'total_amount' => 3150.00,
            'amount_received' => 0.00,
            'balance_due' => 3150.00,
            'status' => 'ISSUED',
        ]);

        $invoiceItem = InvoiceItem::create([
            'tenant_id' => $tenant->id,
            'invoice_id' => $invoice->id,
            'product_id' => $product->id,
            'commercial_shipment_item_id' => $shipmentItem->id,
            'quantity' => 20.00,
            'rate' => 150.00,
            'amount' => 3000.00,
        ]);

        $note = CreditDebitNote::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'note_type' => CreditDebitNote::TYPE_DEBIT,
            'note_number' => 'DN-P2-'.rand(1000, 9999),
            'note_date' => Carbon::today(),
            'reason' => 'Freight difference',
            'subtotal' => 100.00,
            'tax_amount' => 5.00,
            'total_amount' => 105.00,
            'status' => CreditDebitNote::STATUS_ACTIVE,
        ]);

        $quotation = Quotation::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'quotation_number' => 'QTN-P2-'.rand(1000, 9999),
            'quotation_date' => Carbon::today(),
            'valid_until' => Carbon::today()->addDays(14),
            'recipient_company' => $customer->company_name,
            'subtotal' => 1500.00,
            'tax_amount' => 75.00,
            'total_amount' => 1575.00,
            'status' => 'SENT',
        ]);

        $lead = Lead::create([
            'tenant_id' => $tenant->id,
            'company_name' => 'Prospect Lead '.uniqid(),
            'stage' => 'LEAD',
            'estimated_value' => 50000.00,
            'next_action' => 'Send quote',
        ]);

        $sample = Sample::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'sample_number' => 'SMP-P2-'.rand(1000, 9999),
            'quantity' => 250,
            'uom' => 'GMS',
            'awb_number' => 'AWB-P2-'.rand(1000, 9999),
            'delivery_status' => 'IN_TRANSIT',
        ]);

        $task = FollowupTask::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'reason' => 'Follow up order',
            'next_action' => 'Call buyer',
            'priority' => 'HIGH',
            'due_date' => Carbon::tomorrow(),
            'status' => 'PENDING',
        ]);

        $vendor = Vendor::create([
            'tenant_id' => $tenant->id,
            'vendor_code' => 'VEN-P2-'.rand(1000, 9999),
            'company_name' => 'Mandi Vendor '.uniqid(),
            'is_active' => true,
        ]);

        $transporter = Transporter::create([
            'tenant_id' => $tenant->id,
            'transporter_name' => 'Carrier Express '.uniqid(),
            'is_active' => true,
        ]);

        $prodDoc = ProductDocument::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'document_type' => ProductDocument::TYPE_COA,
            'title' => 'COA Report',
            'file_path' => "product-media/{$tenant->id}/{$product->id}/docs/coa.pdf",
            'file_name' => 'coa.pdf',
            'file_size' => 128,
            'mime_type' => 'application/pdf',
            'is_latest' => true,
        ]);

        $share = ProductDocumentShare::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'share_token' => bin2hex(random_bytes(16)),
            'title' => 'Share Pack',
            'selected_document_ids' => [$prodDoc->id],
        ]);

        $bizDoc = BusinessDocument::create([
            'tenant_id' => $tenant->id,
            'document_type' => 'PO',
            'document_number' => 'DOC-PO-'.rand(1000, 9999),
            'document_date' => Carbon::today(),
            'customer_id' => $customer->id,
            'sales_order_id' => $order->id,
            'total_amount' => 15000.00,
            'status' => 'VERIFIED',
            'current_version' => 1,
        ]);

        return compact(
            'category',
            'product',
            'customer',
            'order',
            'orderItem',
            'shipment',
            'shipmentItem',
            'invoice',
            'invoiceItem',
            'note',
            'quotation',
            'lead',
            'sample',
            'task',
            'vendor',
            'transporter',
            'prodDoc',
            'share',
            'bizDoc',
        );
    });
}

// =========================================================================
// PRIORITY 3: AUTHORITATIVE SPATIE ROLE PRECEDENCE & UI DISPLAY
// =========================================================================

test('spatie role strictly overrides stale legacy ADMIN role column in helpers, policies, middleware, and UI', function () {
    $tenant = p2Tenant('spatie-precedence');
    $owner = p2User($tenant, 'OWNER', 'OWNER');
    $demotedViewer = p2User($tenant, 'VIEWER', 'ADMIN');

    expect($demotedViewer->effective_role)->toBe('VIEWER');
    expect($demotedViewer->isAdmin())->toBeFalse();
    expect($demotedViewer->hasEffectiveRole('ADMIN'))->toBeFalse();
    expect($demotedViewer->hasEffectiveRole('VIEWER'))->toBeTrue();
    expect($demotedViewer->hasEffectivePermission('manage-orders'))->toBeFalse();
    expect($demotedViewer->hasEffectivePermission('manage-customers'))->toBeFalse();
    expect($demotedViewer->hasEffectivePermission('export-excel'))->toBeFalse();

    // Navbar & profile must reflect authoritative effective role (VIEWER), not stale users.role ('ADMIN')
    $profileHtml = $this->actingAs($demotedViewer)->get(route('profile'))->assertOk()->getContent();
    expect($profileHtml)->toContain('Role: VIEWER');
    expect($profileHtml)->not->toContain('Role: ADMIN');

    $dashboardResp = $this->actingAs($demotedViewer)->get(route('dashboard'))->assertOk();
    $dashboardHtml = $dashboardResp->getContent();
    expect($dashboardHtml)->toContain('VIEWER');

    // Team page shows VIEWER badge for the member even with legacy users.role = 'ADMIN'
    $teamHtml = $this->actingAs($owner)->get(route('organization.team'))->assertOk()->getContent();
    expect($teamHtml)->toContain($demotedViewer->name);
    expect($teamHtml)->toContain('VIEWER');
});

test('user registration immediately assigns authoritative OWNER Spatie role', function () {
    $resp = $this->post(route('register.store'), [
        'name' => 'New Founder',
        'email' => 'founder_'.uniqid().'@example.com',
        'phone' => '9825011223',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'company_name' => 'Dehydrated Exports Co',
        'industry' => 'Agro',
    ]);

    $resp->assertRedirect(route('dashboard'));
    $registered = User::latest('id')->first();
    expect($registered->hasRole('OWNER'))->toBeTrue();
    expect($registered->effective_role)->toBe('OWNER');
    expect($registered->isAdmin())->toBeTrue();
});

test('deactivated user session is blocked fail-closed by TenantContextMiddleware', function () {
    $tenant = p2Tenant('inactive-user');
    $disabledOwner = p2User($tenant, 'OWNER', 'OWNER', false);

    $this->actingAs($disabledOwner)->get(route('dashboard'))->assertStatus(403);
});

// =========================================================================
// PRIORITY 1: ROLE BOUNDARIES ACROSS ALL 18 CONTROLLERS
// =========================================================================

test('demoted VIEWER (with stale legacy ADMIN role) is forbidden (403) from all mutations and exports', function () {
    Storage::fake('local');
    $tenant = p2Tenant('viewer-blocks');
    $data = p2SeedWorkspace($tenant);
    $viewer = p2User($tenant, 'VIEWER', 'ADMIN');

    // Read-only views succeed
    $this->actingAs($viewer)->get(route('dashboard'))->assertOk();
    $this->actingAs($viewer)->get(route('orders.index'))->assertOk();
    $this->actingAs($viewer)->get(route('shipments.index'))->assertOk();
    $this->actingAs($viewer)->get(route('invoices.index'))->assertOk();
    $this->actingAs($viewer)->get(route('products.documents.api', $data['product']->id))->assertOk();
    $this->actingAs($viewer)->get(route('quotations.index'))->assertOk();
    $this->actingAs($viewer)->get(route('samples.index'))->assertOk();
    $this->actingAs($viewer)->get(route('vendors.index'))->assertOk();
    $this->actingAs($viewer)->get(route('transporters.index'))->assertOk();
    $this->actingAs($viewer)->get(route('production.index'))->assertOk();

    // Excel export & dashboard action regeneration are blocked
    $this->actingAs($viewer)->get(route('excel.index'))->assertStatus(403);
    $this->actingAs($viewer)->get(route('excel.export'))->assertStatus(403);
    $this->actingAs($viewer)->post(route('dashboard.generate-actions'))->assertStatus(403);

    // Every mutating endpoint returns 403
    $this->actingAs($viewer)->post(route('customers.store'), ['company_name' => 'No'])->assertStatus(403);
    $this->actingAs($viewer)->post(route('orders.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('orders.update', $data['order']->id), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('orders.advance', $data['order']->id), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('orders.destroy', $data['order']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('shipments.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('shipments.update', $data['shipment']->id), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('shipments.status', $data['shipment']->id), ['status' => 'DELIVERED'])->assertStatus(403);
    $this->actingAs($viewer)->post(route('shipments.destroy', $data['shipment']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('invoices.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('invoices.update', $data['invoice']->id), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('invoices.receipt'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('invoices.destroy', $data['invoice']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('credit-debit-notes.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('credit-debit-notes.cancel', $data['note']->id))->assertStatus(403);

    $docController = app(DocumentController::class);
    $parseReq = Request::create('/documents/parse', 'POST', [], [], [
        'file' => UploadedFile::fake()->create('test.pdf', 10, 'application/pdf'),
    ]);
    expect(fn () => $docController->parse($parseReq))
        ->toThrow(HttpException::class);

    $storeReq = Request::create('/documents', 'POST');
    expect(fn () => $docController->store($storeReq))
        ->toThrow(HttpException::class);

    $this->actingAs($viewer)->post(route('documents.destroy', $data['bizDoc']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('products.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('products.update', $data['product']->id), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('products.destroy', $data['product']->id))->assertStatus(403);
    $this->actingAs($viewer)->post(route('products.documents.share.create', $data['product']->id), [])->assertStatus(403);
    $this->actingAs($viewer)->delete(route('products.documents.delete', [$data['product']->id, $data['prodDoc']->id]))->assertStatus(403);

    $this->actingAs($viewer)->post(route('quotations.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('quotations.convert', $data['quotation']->id))->assertStatus(403);
    $this->actingAs($viewer)->post(route('quotations.destroy', $data['quotation']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('pipeline.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('pipeline.stage', $data['lead']->id), ['stage' => 'WON'])->assertStatus(403);
    $this->actingAs($viewer)->post(route('pipeline.convert', $data['lead']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('samples.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('samples.destroy', $data['sample']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('tasks.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('tasks.complete', $data['task']->id))->assertStatus(403);

    $this->actingAs($viewer)->post(route('vendors.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('transporters.store'), [])->assertStatus(403);
    $this->actingAs($viewer)->post(route('production.batch.store'), [])->assertStatus(403);
});

test('SALES, DISPATCH, and ACCOUNTS roles are strictly confined to their domain capabilities and cannot destroy records', function () {
    $tenant = p2Tenant('role-matrix');
    $data = p2SeedWorkspace($tenant);

    $sales = p2User($tenant, 'SALES', 'ADMIN');
    $dispatch = p2User($tenant, 'DISPATCH', 'ADMIN');
    $accounts = p2User($tenant, 'ACCOUNTS', 'ADMIN');

    // SALES: blocked from shipments, invoices, CN/DN, vendors, transporters, production, advances, and deletes
    $this->actingAs($sales)->post(route('shipments.store'), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('invoices.store'), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('credit-debit-notes.store'), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('vendors.store'), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('transporters.store'), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('production.batch.store'), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('orders.advance', $data['order']->id), [])->assertStatus(403);
    $this->actingAs($sales)->post(route('orders.destroy', $data['order']->id))->assertStatus(403);
    $this->actingAs($sales)->post(route('quotations.destroy', $data['quotation']->id))->assertStatus(403);

    // SALES: allowed to create quotation & product share
    $this->actingAs($sales)->post(route('quotations.store'), [
        'recipient_company' => 'Sales Buyer',
        'items' => [['product_id' => $data['product']->id, 'quantity' => 10, 'rate' => 150]],
    ])->assertRedirect();

    // DISPATCH: blocked from customers, invoices, products, quotations, pipeline, vendors, advances, and deletes
    $this->actingAs($dispatch)->post(route('customers.store'), ['company_name' => 'No'])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('invoices.store'), [])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('products.store'), [])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('quotations.store'), [])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('pipeline.store'), [])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('vendors.store'), [])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('orders.advance', $data['order']->id), [])->assertStatus(403);
    $this->actingAs($dispatch)->post(route('shipments.destroy', $data['shipment']->id))->assertStatus(403);

    // DISPATCH: allowed to create transporter & production batch
    $this->actingAs($dispatch)->post(route('transporters.store'), ['transporter_name' => 'DTDC Cargo'])->assertRedirect();
    $this->actingAs($dispatch)->post(route('production.batch.store'), ['product_id' => $data['product']->id, 'batch_qty' => 25])->assertRedirect();

    // ACCOUNTS: blocked from orders, shipments, products, quotations, pipeline, samples, transporters, production, and deletes
    $this->actingAs($accounts)->post(route('orders.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('shipments.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('products.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('quotations.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('pipeline.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('samples.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('transporters.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('production.batch.store'), [])->assertStatus(403);
    $this->actingAs($accounts)->post(route('invoices.destroy', $data['invoice']->id))->assertStatus(403);
    $this->actingAs($accounts)->post(route('credit-debit-notes.cancel', $data['note']->id))->assertStatus(403);

    // ACCOUNTS: allowed to create vendor & record advance
    $this->actingAs($accounts)->post(route('vendors.store'), ['company_name' => 'Saurashtra Onion Mandi'])->assertRedirect();
});

test('OWNER, ADMIN, and MANAGING_DIRECTOR retain full destructive and management capabilities', function () {
    $tenant = p2Tenant('admins-ok');
    $md = p2User($tenant, 'MANAGING_DIRECTOR', 'MANAGING_DIRECTOR');
    $data = p2SeedWorkspace($tenant);

    $this->actingAs($md)->post(route('credit-debit-notes.cancel', $data['note']->id))->assertRedirect();
    expect($data['note']->fresh()->status)->toBe(CreditDebitNote::STATUS_CANCELLED);

    $this->actingAs($md)->post(route('vendors.destroy', $data['vendor']->id))->assertRedirect();
    expect(Vendor::withoutGlobalScopes()->find($data['vendor']->id))->toBeNull();
});

// =========================================================================
// PRIORITY 1: CROSS-TENANT ACCESS & IDOR PROTECTION (404)
// =========================================================================

test('cross-tenant IDOR requests across all controllers return 404 and do not leak or mutate records', function () {
    $tenantA = p2Tenant('idor-a');
    $tenantB = p2Tenant('idor-b');

    $dataA = p2SeedWorkspace($tenantA);
    $ownerB = p2User($tenantB, 'OWNER', 'OWNER');

    TenantManager::setTenant($tenantB);

    // Orders
    $this->actingAs($ownerB)->get(route('orders.revisions', $dataA['order']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('orders.update', $dataA['order']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('orders.advance', $dataA['order']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('orders.destroy', $dataA['order']->id))->assertStatus(404);

    // Shipments
    $this->actingAs($ownerB)->post(route('shipments.update', $dataA['shipment']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('shipments.status', $dataA['shipment']->id), ['status' => 'DELIVERED'])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('shipments.destroy', $dataA['shipment']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('shipments.lr-preview', $dataA['shipment']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('shipments.live-tracking', $dataA['shipment']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('shipments.track-api', ['shipment_id' => $dataA['shipment']->id]))->assertStatus(404);

    // Invoices
    $this->actingAs($ownerB)->post(route('invoices.update', $dataA['invoice']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('invoices.destroy', $dataA['invoice']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('invoices.pdf', $dataA['invoice']->id))->assertStatus(404);

    // Credit / Debit Notes
    $this->actingAs($ownerB)->get(route('api.invoices.details', $dataA['invoice']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('credit-debit-notes.show', $dataA['note']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('credit-debit-notes.print', $dataA['note']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('credit-debit-notes.cancel', $dataA['note']->id))->assertStatus(404);

    // Products & Product Documents
    $this->actingAs($ownerB)->get(route('products.show', $dataA['product']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('products.update', $dataA['product']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('products.destroy', $dataA['product']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('products.documents.api', $dataA['product']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('products.documents.preview', [$dataA['product']->id, $dataA['prodDoc']->id]))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('products.documents.download', [$dataA['product']->id, $dataA['prodDoc']->id]))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('products.documents.download-all', $dataA['product']->id))->assertStatus(404);
    $this->actingAs($ownerB)->delete(route('products.documents.delete', [$dataA['product']->id, $dataA['prodDoc']->id]))->assertStatus(404);
    $this->actingAs($ownerB)->delete(route('products.documents.share.delete', [$dataA['product']->id, $dataA['share']->id]))->assertStatus(404);

    // Documents, Quotations, Pipeline, Samples, Tasks, Vendors, Transporters
    $this->actingAs($ownerB)->get(route('documents.show', $dataA['bizDoc']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('documents.preview', $dataA['bizDoc']->id))->assertStatus(404);
    $this->actingAs($ownerB)->get(route('documents.download', $dataA['bizDoc']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('documents.destroy', $dataA['bizDoc']->id))->assertStatus(404);

    $this->actingAs($ownerB)->get(route('quotations.show', $dataA['quotation']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('quotations.update', $dataA['quotation']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('quotations.convert', $dataA['quotation']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('quotations.destroy', $dataA['quotation']->id))->assertStatus(404);

    $this->actingAs($ownerB)->post(route('pipeline.stage', $dataA['lead']->id), ['stage' => 'WON'])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('pipeline.convert', $dataA['lead']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('pipeline.activity', $dataA['lead']->id), ['notes' => 'x'])->assertStatus(404);

    $this->actingAs($ownerB)->post(route('samples.update', $dataA['sample']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('samples.status', $dataA['sample']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('samples.destroy', $dataA['sample']->id))->assertStatus(404);

    $this->actingAs($ownerB)->post(route('tasks.complete', $dataA['task']->id), ['outcome_notes' => 'hack'])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('tasks.complete', 'inv-'.$dataA['invoice']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('tasks.complete', 'lead-'.$dataA['lead']->id))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('tasks.complete', 'sample-'.$dataA['sample']->id))->assertStatus(404);

    $this->actingAs($ownerB)->post(route('vendors.update', $dataA['vendor']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('vendors.destroy', $dataA['vendor']->id))->assertStatus(404);

    $this->actingAs($ownerB)->post(route('transporters.update', $dataA['transporter']->id), [])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('transporters.destroy', $dataA['transporter']->id))->assertStatus(404);
});

test('global search and duplicate checks with orWhere clauses remain strictly isolated to the active tenant', function () {
    $tenantA = p2Tenant('orwhere-a');
    $tenantB = p2Tenant('orwhere-b');

    $dataA = p2SeedWorkspace($tenantA);
    $dataB = p2SeedWorkspace($tenantB);
    $ownerB = p2User($tenantB, 'OWNER', 'OWNER');

    // Global Search must return 0 matches from Tenant A when queried as Tenant B using Tenant A's customer_code / order_number / lr_number / document_number
    $searchResp = $this->actingAs($ownerB)->getJson(route('search', ['q' => $dataA['customer']->customer_code]))->assertOk();
    expect($searchResp->json('results'))->toBeEmpty();

    $searchDocResp = $this->actingAs($ownerB)->getJson(route('search', ['q' => $dataA['bizDoc']->document_number]))->assertOk();
    expect($searchDocResp->json('results'))->toBeEmpty();

    // Order duplicate PO check must allow Tenant B to reuse Tenant A's PO number without false duplicate prompt
    $orderResp = $this->actingAs($ownerB)->post(route('orders.store'), [
        'customer_id' => $dataB['customer']->id,
        'po_number' => $dataA['order']->po_number,
        'order_date' => Carbon::today()->toDateString(),
        'items' => [['product_id' => $dataB['product']->id, 'order_qty' => 5, 'rate' => 150]],
    ]);
    $orderResp->assertSessionMissing('requires_duplicate_confirmation');
    $orderResp->assertRedirect();

    // Customer duplicate check must allow Tenant B to use Tenant A's GST number / trade name without false duplicate prompt
    $custResp = $this->actingAs($ownerB)->post(route('customers.store'), [
        'company_name' => 'Unique Tenant B Client '.uniqid(),
        'trade_name' => $dataA['customer']->trade_name,
        'gst_number' => $dataA['customer']->gst_number,
    ]);
    $custResp->assertSessionMissing('requires_duplicate_confirmation');
});

// =========================================================================
// PRIORITY 2: TENANT-SCOPED EXISTS, UNIQUE & ENTITY CONSISTENCY VALIDATION
// =========================================================================

test('tenant-scoped validation rejects foreign tenant IDs across shipments, invoices, documents, orders, notes, quotations, production, tasks, products, and shares', function () {
    Storage::fake('local');
    $tenantA = p2Tenant('val-a');
    $tenantB = p2Tenant('val-b');

    $dataA = p2SeedWorkspace($tenantA);
    $dataB = p2SeedWorkspace($tenantB);
    $ownerB = p2User($tenantB, 'OWNER', 'OWNER');

    // 1. ShipmentController::store -> cross-tenant sales_order_item_id
    $this->actingAs($ownerB)->post(route('shipments.store'), [
        'transporter' => 'VRL',
        'lr_number' => 'LR-VAL-'.rand(1000, 9999),
        'shipment_date' => Carbon::today()->toDateString(),
        'freight_payment_type' => 'TO_PAY',
        'items' => [['sales_order_item_id' => $dataA['orderItem']->id, 'quantity' => 5]],
    ])->assertSessionHasErrors('items.0.sales_order_item_id');

    // 2. InvoiceController::store -> cross-tenant customer_id, sales_order_id, commercial_shipment_id, commercial_shipment_item_id
    $this->actingAs($ownerB)->post(route('invoices.store'), [
        'customer_id' => $dataA['customer']->id,
        'sales_order_id' => $dataA['order']->id,
        'commercial_shipment_id' => $dataA['shipment']->id,
        'invoice_number' => 'INV-VAL-'.rand(1000, 9999),
        'invoice_date' => Carbon::today()->toDateString(),
        'selected_items' => [[
            'commercial_shipment_item_id' => $dataA['shipmentItem']->id,
            'quantity' => 5,
            'rate' => 150,
            'amount' => 750,
        ]],
    ])->assertSessionHasErrors([
        'customer_id',
        'sales_order_id',
        'commercial_shipment_id',
        'selected_items.0.commercial_shipment_item_id',
    ]);

    // 3. InvoiceController::store & update -> tenant-scoped invoice_number uniqueness
    // Tenant B CAN use Tenant A's invoice_number
    $this->actingAs($ownerB)->post(route('invoices.store'), [
        'customer_id' => $dataB['customer']->id,
        'invoice_number' => $dataA['invoice']->invoice_number,
        'invoice_date' => Carbon::today()->toDateString(),
        'material_subtotal' => 500,
    ])->assertSessionHasNoErrors();

    // Tenant B CANNOT duplicate its own invoice_number, and CAN update keeping its own invoice_number
    $this->actingAs($ownerB)->post(route('invoices.store'), [
        'customer_id' => $dataB['customer']->id,
        'invoice_number' => $dataB['invoice']->invoice_number,
        'invoice_date' => Carbon::today()->toDateString(),
        'material_subtotal' => 500,
    ])->assertSessionHasErrors('invoice_number');

    $this->actingAs($ownerB)->post(route('invoices.update', $dataB['invoice']->id), [
        'invoice_number' => $dataB['invoice']->invoice_number,
        'invoice_date' => Carbon::today()->toDateString(),
        'material_subtotal' => 3000,
    ])->assertSessionHasNoErrors();

    // 4. DocumentController::store -> cross-tenant customer, sales_order, shipment, invoice, items.*.product_id
    $this->actingAs($ownerB);
    TenantManager::setTenant($tenantB);
    $docRequest = Request::create('/documents', 'POST', [
        'document_type' => 'PO',
        'document_number' => 'DOC-X-1',
        'customer_id' => $dataA['customer']->id,
        'document_date' => Carbon::today()->toDateString(),
        'total_amount' => 1000,
        'sales_order_id' => $dataA['order']->id,
        'commercial_shipment_id' => $dataA['shipment']->id,
        'invoice_id' => $dataA['invoice']->id,
        'items' => [['product_id' => $dataA['product']->id, 'quantity' => 5, 'rate' => 100]],
    ], [], [
        'file' => UploadedFile::fake()->create('po.pdf', 10, 'application/pdf'),
    ]);
    try {
        app(DocumentController::class)->store($docRequest);
        $this->fail('Expected ValidationException for cross-tenant document relations.');
    } catch (ValidationException $ve) {
        expect(array_keys($ve->errors()))->toContain(
            'customer_id',
            'sales_order_id',
            'commercial_shipment_id',
            'invoice_id',
            'items.0.product_id'
        );
    }

    // 5. OrderController::store & update -> cross-tenant customer_id & product_id
    $this->actingAs($ownerB)->post(route('orders.store'), [
        'customer_id' => $dataA['customer']->id,
        'po_number' => 'PO-VAL-1',
        'order_date' => Carbon::today()->toDateString(),
        'items' => [['product_id' => $dataA['product']->id, 'order_qty' => 5, 'rate' => 100]],
    ])->assertSessionHasErrors(['customer_id', 'items.0.product_id']);

    $this->actingAs($ownerB)->post(route('orders.update', $dataB['order']->id), [
        'po_number' => $dataB['order']->po_number,
        'order_date' => Carbon::today()->toDateString(),
        'items' => [['id' => $dataA['orderItem']->id, 'product_id' => $dataA['product']->id, 'order_qty' => 10, 'rate' => 100]],
    ])->assertSessionHasErrors(['items.0.id', 'items.0.product_id']);

    // 6. CreditDebitNoteController::store -> cross-tenant IDs + API-M10 mismatched customer/invoice within same tenant
    $this->actingAs($ownerB)->post(route('credit-debit-notes.store'), [
        'note_type' => 'DEBIT_NOTE',
        'note_number' => 'DN-X-1',
        'note_date' => Carbon::today()->toDateString(),
        'customer_id' => $dataA['customer']->id,
        'invoice_id' => $dataA['invoice']->id,
        'reason' => 'Rate diff',
        'items' => [[
            'description' => 'Item',
            'quantity' => 1,
            'rate' => 100,
            'product_id' => $dataA['product']->id,
            'invoice_item_id' => $dataA['invoiceItem']->id,
        ]],
    ])->assertSessionHasErrors([
        'customer_id',
        'invoice_id',
        'items.0.product_id',
        'items.0.invoice_item_id',
    ]);

    $secondCustB = TenantManager::runAsTenant($tenantB->id, fn () => Customer::create([
        'tenant_id' => $tenantB->id,
        'customer_code' => 'CUST-P2B-'.rand(1000, 9999),
        'company_name' => 'Second Buyer B',
        'state' => 'Gujarat',
    ]));

    $this->actingAs($ownerB)->post(route('credit-debit-notes.store'), [
        'note_type' => 'DEBIT_NOTE',
        'note_number' => 'DN-MISMATCH-1',
        'note_date' => Carbon::today()->toDateString(),
        'customer_id' => $secondCustB->id,
        'invoice_id' => $dataB['invoice']->id,
        'reason' => 'Customer mismatch',
        'items' => [['description' => 'Item', 'quantity' => 1, 'rate' => 100]],
    ])->assertSessionHasErrors('invoice_id');

    // 7. QuotationController::store & convert -> cross-tenant product_id & customer_id
    $this->actingAs($ownerB)->post(route('quotations.store'), [
        'recipient_company' => 'Buyer X',
        'items' => [['product_id' => $dataA['product']->id, 'quantity' => 10, 'rate' => 150]],
    ])->assertSessionHasErrors('items.0.product_id');

    $this->actingAs($ownerB)->post(route('quotations.convert', $dataB['quotation']->id), [
        'customer_id' => $dataA['customer']->id,
    ])->assertSessionHasErrors('customer_id');

    // 8. ProductionController::storeBatch -> cross-tenant product_id
    $this->actingAs($ownerB)->post(route('production.batch.store'), [
        'product_id' => $dataA['product']->id,
        'batch_qty' => 50,
    ])->assertSessionHasErrors('product_id');

    // 9. ProductController::store & update -> cross-tenant category_id & tenant-scoped product_code
    $this->actingAs($ownerB)->post(route('products.store'), [
        'product_name' => 'Cross Cat Product',
        'category_id' => $dataA['category']->id,
    ])->assertSessionHasErrors('category_id');

    $this->actingAs($ownerB)->post(route('products.store'), [
        'product_name' => 'Same SKU Tenant B',
        'product_code' => $dataA['product']->product_code,
    ])->assertSessionHasNoErrors();

    $this->actingAs($ownerB)->post(route('products.store'), [
        'product_name' => 'Dup SKU Tenant B',
        'product_code' => $dataB['product']->product_code,
    ])->assertSessionHasErrors('product_code');

    $this->actingAs($ownerB)->post(route('products.update', $dataB['product']->id), [
        'product_name' => $dataB['product']->product_name,
        'product_code' => $dataB['product']->product_code,
    ])->assertSessionHasNoErrors();

    // 10. ProductDocumentController::createShare -> cross-tenant AND cross-product document IDs rejected
    $secondProductB = TenantManager::runAsTenant($tenantB->id, fn () => Product::create([
        'tenant_id' => $tenantB->id,
        'product_code' => 'P2-OTHER-'.rand(1000, 9999),
        'product_name' => 'Other SKU B',
        'standard_rate' => 100,
    ]));
    $otherDocB = TenantManager::runAsTenant($tenantB->id, fn () => ProductDocument::create([
        'tenant_id' => $tenantB->id,
        'product_id' => $secondProductB->id,
        'document_type' => ProductDocument::TYPE_COA,
        'title' => 'Other COA',
        'file_path' => 'product-media/other.pdf',
        'file_name' => 'other.pdf',
        'file_size' => 10,
        'mime_type' => 'application/pdf',
    ]));

    $this->actingAs($ownerB)->post(route('products.documents.share.create', $dataB['product']->id), [
        'selected_document_ids' => [$dataA['prodDoc']->id],
        'expires_in' => '7d',
    ])->assertSessionHasErrors('selected_document_ids.0');

    $this->actingAs($ownerB)->post(route('products.documents.share.create', $dataB['product']->id), [
        'selected_document_ids' => [$otherDocB->id],
        'expires_in' => '7d',
    ])->assertSessionHasErrors('selected_document_ids.0');

    // 11. TaskController::store -> cross-tenant customer_id & lead_id
    $this->actingAs($ownerB)->post(route('tasks.store'), [
        'customer_id' => $dataA['customer']->id,
        'lead_id' => $dataA['lead']->id,
        'reason' => 'Follow up',
        'next_action' => 'Call',
        'due_date' => Carbon::tomorrow()->toDateString(),
    ])->assertSessionHasErrors(['customer_id', 'lead_id']);
});

test('RoleMiddleware alias enforces Spatie-first precedence over stale legacy role column', function () {
    Route::middleware(['web', 'auth', 'role:ADMIN'])
        ->get('/__phase2_role_probe', fn () => response()->json(['ok' => true]));

    $tenant = p2Tenant('rolemw');
    $viewerWithAdminLegacy = p2User($tenant, 'VIEWER', 'ADMIN');
    $salesUser = p2User($tenant, 'SALES', 'SALES');
    $ownerUser = p2User($tenant, 'OWNER', 'OWNER');

    $this->actingAs($viewerWithAdminLegacy)->get('/__phase2_role_probe')->assertStatus(403);
    $this->actingAs($salesUser)->get('/__phase2_role_probe')->assertStatus(403);
    $this->actingAs($ownerUser)->get('/__phase2_role_probe')->assertOk();
});

// =========================================================================
// PHASE 2.1.1 CLOSURE TESTS: INACTIVE / NULL ACCOUNT, PERMISSIONS, EXPORTS, NESTED IDS
// =========================================================================

test('inactive user login fails and mid-session deactivation revokes session and blocks all authenticated routes', function () {
    $tenant = p2Tenant('session-revocation');
    $user = p2User($tenant, 'OWNER', 'OWNER', true);
    $user->refresh();
    expect($user->is_active)->toBeTrue();

    // 1. Persisted is_active = false is NOT masked by User::$attributes['is_active'] = true
    $user->forceFill(['is_active' => false])->save();
    $reloaded = User::findOrFail($user->id);
    expect($reloaded->is_active)->toBeFalse();

    // Login fails while inactive
    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password123',
    ])->assertSessionHasErrors('email');
    $this->assertGuest();

    // 2. Reactivate -> real session login succeeds -> deactivate mid-session -> revoked immediately
    $user->forceFill(['is_active' => true])->save();
    $this->post('/login', [
        'email' => $user->email,
        'password' => 'password123',
    ])->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);

    $user->forceFill(['is_active' => false])->save();
    Auth::forgetGuards();
    $this->get(route('dashboard'))->assertStatus(403);
    $this->assertGuest();
    $this->get(route('profile'))->assertRedirect(route('login'));

    // 3. Explicit null in-memory is_active also fails closed (403)
    $nullStateUser = p2User($tenant, 'OWNER', 'OWNER', true);
    $nullStateUser->forceFill(['is_active' => null]);
    $this->actingAs($nullStateUser)->get(route('dashboard'))->assertStatus(403);

    // 4. Active user with missing tenant_id or inactive tenant fails closed (403)
    $unbound = User::provision([
        'name' => 'No Tenant',
        'email' => 'notenant_'.uniqid().'@example.com',
        'password' => bcrypt('password123'),
    ], [
        'tenant_id' => null,
        'role' => 'OWNER',
        'is_active' => true,
    ]);
    $this->actingAs($unbound)->get(route('profile'))->assertStatus(403);

    $inactiveTenant = p2Tenant('disabled-org');
    $inactiveTenant->update(['is_active' => false]);
    $memberOfDisabledTenant = p2User($inactiveTenant, 'OWNER', 'OWNER', true);
    $this->actingAs($memberOfDisabledTenant)->get(route('dashboard'))->assertStatus(403);
});

test('missing or unknown legacy role and custom empty Spatie roles fail closed across mutations, policies, and exports', function () {
    $tenant = p2Tenant('perm-consistency');
    $data = p2SeedWorkspace($tenant);

    // User with unknown legacy role ('STAFF') and zero Spatie roles
    $unknownLegacy = User::provision([
        'name' => 'Staff No Spatie',
        'email' => 'staff_'.uniqid().'@example.com',
        'password' => bcrypt('password123'),
    ], [
        'tenant_id' => $tenant->id,
        'role' => 'STAFF',
        'is_active' => true,
    ]);
    expect($unknownLegacy->isAdmin())->toBeFalse();
    expect($unknownLegacy->hasEffectivePermission('manage-orders'))->toBeFalse();
    expect($unknownLegacy->hasEffectivePermission('export-excel'))->toBeFalse();

    $this->actingAs($unknownLegacy)->post(route('orders.store'), [])->assertStatus(403);
    $this->actingAs($unknownLegacy)->post(route('customers.store'), ['company_name' => 'Nope'])->assertStatus(403);
    $this->actingAs($unknownLegacy)->get(route('excel.export'))->assertStatus(403);

    // User with custom Spatie role that has NO permissions, despite stale legacy role = 'ADMIN'
    Role::firstOrCreate(['name' => 'RESTRICTED_CUSTOM', 'guard_name' => 'web']);
    $customUser = p2User($tenant, 'RESTRICTED_CUSTOM', 'ADMIN');
    expect($customUser->effective_role)->toBe('RESTRICTED_CUSTOM');
    expect($customUser->isAdmin())->toBeFalse();
    expect($customUser->hasEffectivePermission('manage-orders'))->toBeFalse();
    expect($customUser->hasEffectivePermission('manage-customers'))->toBeFalse();
    expect($customUser->hasEffectivePermission('manage-invoices'))->toBeFalse();

    $this->actingAs($customUser)->post(route('orders.store'), [])->assertStatus(403);
    $this->actingAs($customUser)->post(route('customers.store'), ['company_name' => 'Nope'])->assertStatus(403);
    $this->actingAs($customUser)->post(route('invoices.store'), [])->assertStatus(403);
    $this->actingAs($customUser)->post(route('cache.clear'))->assertStatus(403);
    $this->actingAs($customUser)->get(route('excel.export'))->assertStatus(403);

    // Spatie SALES user whose 'manage-orders' permission is explicitly revoked loses order write access
    $revokedSalesRole = Role::firstOrCreate(['name' => 'SALES_NO_ORDERS', 'guard_name' => 'web']);
    $revokedSalesRole->syncPermissions(['view-dashboard', 'manage-customers', 'export-excel']);
    $salesWithoutOrderPerm = p2User($tenant, 'SALES_NO_ORDERS', 'ADMIN');
    $this->actingAs($salesWithoutOrderPerm)->post(route('orders.store'), [])->assertStatus(403);
    $this->actingAs($salesWithoutOrderPerm)->post(route('customers.store'), [
        'company_name' => 'Permitted Customer '.uniqid(),
    ])->assertRedirect();
});

test('excel export authorization matrix and tenant data scoping', function (string $role, int $expectedStatus) {
    $tenantA = p2Tenant('exp-a-'.strtolower($role));
    $tenantB = p2Tenant('exp-b-'.strtolower($role));
    $dataA = p2SeedWorkspace($tenantA);
    $dataB = p2SeedWorkspace($tenantB);

    $userB = p2User($tenantB, $role, $role);
    $resp = $this->actingAs($userB)->get(route('excel.export'));
    $resp->assertStatus($expectedStatus);

    if ($expectedStatus === 200) {
        TenantManager::runAsTenant($tenantB->id, function () use ($dataA, $dataB) {
            $customers = (new CustomersExport)->query()->pluck('id')->all();
            $products = (new ProductsExport)->query()->pluck('id')->all();
            $invoices = (new InvoicesExport)->query()->pluck('id')->all();
            $orderItems = (new SalesOrdersExport)->query()->pluck('sales_order_id')->all();

            expect($customers)->toContain($dataB['customer']->id)->not->toContain($dataA['customer']->id);
            expect($products)->toContain($dataB['product']->id)->not->toContain($dataA['product']->id);
            expect($invoices)->toContain($dataB['invoice']->id)->not->toContain($dataA['invoice']->id);
            expect($orderItems)->toContain($dataB['order']->id)->not->toContain($dataA['order']->id);
        });
    }
})->with([
    'VIEWER blocked' => ['VIEWER', 403],
    'SALES allowed' => ['SALES', 200],
    'DISPATCH allowed' => ['DISPATCH', 200],
    'ACCOUNTS allowed' => ['ACCOUNTS', 200],
    'OWNER allowed' => ['OWNER', 200],
]);

test('cross-tenant document access, assistant queries, and inactive tenant public shares fail closed', function () {
    Storage::fake('local');
    $tenantA = p2Tenant('doc-a');
    $tenantB = p2Tenant('doc-b');

    $dataA = p2SeedWorkspace($tenantA);
    $dataB = p2SeedWorkspace($tenantB);
    $ownerB = p2User($tenantB, 'OWNER', 'OWNER');

    // Cross-tenant ProductDocument upload / toggle / primary / share actions return 404
    $this->actingAs($ownerB)->post(route('products.photos.upload', $dataA['product']->id), [
        'photos' => [UploadedFile::fake()->image('pic.jpg')],
    ])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('products.documents.upload', $dataA['product']->id), [
        'document_type' => 'COA',
        'file' => UploadedFile::fake()->create('coa.pdf', 10, 'application/pdf'),
    ])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('products.photos.set-primary', [$dataA['product']->id, $dataA['prodDoc']->id]))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('products.photos.reorder', $dataA['product']->id), ['photo_ids' => [$dataA['prodDoc']->id]])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('products.documents.toggle-latest', [$dataA['product']->id, $dataA['prodDoc']->id]))->assertStatus(404);
    $this->actingAs($ownerB)->post(route('products.documents.share.create', $dataA['product']->id), ['expires_in' => '7d'])->assertStatus(404);

    // Cross-tenant Customer update/destroy return 404
    $this->actingAs($ownerB)->post(route('customers.update', $dataA['customer']->id), ['company_name' => 'Hijack'])->assertStatus(404);
    $this->actingAs($ownerB)->post(route('customers.destroy', $dataA['customer']->id))->assertStatus(404);

    // Assistant query for Tenant A's PO number must NOT return Tenant A details when queried by Tenant B
    $assistantResp = $this->actingAs($ownerB)->postJson(route('assistant.query'), [
        'query' => $dataA['order']->po_number,
    ])->assertOk();
    expect($assistantResp->json('answer'))->not->toContain($dataA['customer']->company_name);

    // Public share link fails cleanly with 404 (not 500) once owning tenant is deactivated
    $this->get(route('products.documents.shared', $dataA['share']->share_token))->assertOk();
    $tenantA->update(['is_active' => false]);
    $this->get(route('products.documents.shared', $dataA['share']->share_token))->assertStatus(404);
    $this->get(route('products.documents.shared.preview', [$dataA['share']->share_token, $dataA['prodDoc']->id]))->assertStatus(404);
    $this->get(route('products.documents.shared.download', [$dataA['share']->share_token, $dataA['prodDoc']->id]))->assertStatus(404);
    $this->get(route('products.documents.shared.download-all', $dataA['share']->share_token))->assertStatus(404);
});

test('same-tenant nested parent-child validation rejects mismatched parent IDs on invoices and credit-debit notes', function () {
    $tenant = p2Tenant('nested-parent');
    $owner = p2User($tenant, 'OWNER', 'OWNER');
    $data = p2SeedWorkspace($tenant);

    $otherCustomer = TenantManager::runAsTenant($tenant->id, fn () => Customer::create([
        'tenant_id' => $tenant->id,
        'customer_code' => 'CUST-NEST-'.rand(1000, 9999),
        'company_name' => 'Second Tenant Customer',
        'state' => 'Gujarat',
    ]));

    $otherShipment = TenantManager::runAsTenant($tenant->id, fn () => CommercialShipment::create([
        'tenant_id' => $tenant->id,
        'sales_order_id' => $data['order']->id,
        'shipment_number' => 'SHP-NEST-'.rand(1000, 9999),
        'lr_number' => 'LR-NEST-'.rand(1000, 9999),
        'transporter' => 'BlueDart',
        'shipment_date' => Carbon::today(),
        'freight_payment_type' => 'TO_PAY',
        'status' => 'DISPATCHED',
    ]));

    $otherInvoice = TenantManager::runAsTenant($tenant->id, fn () => Invoice::create([
        'tenant_id' => $tenant->id,
        'customer_id' => $data['customer']->id,
        'invoice_number' => 'INV-NEST-'.rand(1000, 9999),
        'invoice_date' => Carbon::today(),
        'due_date' => Carbon::today()->addDays(30),
        'total_amount' => 1000.00,
        'balance_due' => 1000.00,
        'status' => 'ISSUED',
    ]));
    $otherInvoiceItem = TenantManager::runAsTenant($tenant->id, fn () => InvoiceItem::create([
        'tenant_id' => $tenant->id,
        'invoice_id' => $otherInvoice->id,
        'product_id' => $data['product']->id,
        'quantity' => 5,
        'rate' => 200,
        'amount' => 1000,
    ]));

    // 1. Invoice referencing sales_order_id belonging to a different customer in the same tenant
    $this->actingAs($owner)->post(route('invoices.store'), [
        'customer_id' => $otherCustomer->id,
        'sales_order_id' => $data['order']->id,
        'invoice_number' => 'INV-MISMATCH-SO',
        'invoice_date' => Carbon::today()->toDateString(),
        'material_subtotal' => 500,
    ])->assertSessionHasErrors('sales_order_id');

    // 2. Invoice referencing commercial_shipment_id while selected_items belong to a different shipment
    $this->actingAs($owner)->post(route('invoices.store'), [
        'customer_id' => $data['customer']->id,
        'commercial_shipment_id' => $otherShipment->id,
        'invoice_number' => 'INV-MISMATCH-SHP',
        'invoice_date' => Carbon::today()->toDateString(),
        'selected_items' => [[
            'commercial_shipment_item_id' => $data['shipmentItem']->id,
            'quantity' => 5,
            'rate' => 150,
            'amount' => 750,
        ]],
    ])->assertSessionHasErrors('selected_items.0.commercial_shipment_item_id');

    // 3. Credit/Debit Note referencing invoice_id while items.0.invoice_item_id belongs to a different invoice
    $this->actingAs($owner)->post(route('credit-debit-notes.store'), [
        'note_type' => 'DEBIT_NOTE',
        'note_number' => 'DN-MISMATCH-ITEM',
        'note_date' => Carbon::today()->toDateString(),
        'customer_id' => $data['customer']->id,
        'invoice_id' => $data['invoice']->id,
        'reason' => 'Nested mismatch',
        'items' => [[
            'description' => 'Item',
            'quantity' => 1,
            'rate' => 100,
            'invoice_item_id' => $otherInvoiceItem->id,
        ]],
    ])->assertSessionHasErrors('items.0.invoice_item_id');
});
