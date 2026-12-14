<?php

use App\Exports\CreditDebitNotesExport;
use App\Exports\CustomersExport;
use App\Exports\InvoicesExport;
use App\Exports\MasterWorkbookExport;
use App\Exports\ProductsExport;
use App\Exports\PurchaseOrdersExport;
use App\Exports\QuotationsExport;
use App\Exports\SalesOrdersExport;
use App\Exports\ShipmentsExport;
use App\Models\CommercialShipment;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Lead;
use App\Models\Product;
use App\Models\PurchaseOrder;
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
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Spatie\Permission\Models\Role;

function p210Tenant(string $suffix): Tenant
{
    return Tenant::create([
        'name' => "Phase210 Org {$suffix}",
        'slug' => 'p210-'.$suffix.'-'.Str::lower(Str::random(5)),
        'currency_code' => 'INR',
        'currency_symbol' => '₹',
        'tax_id_label' => 'GSTIN',
        'tax_id_number' => '24AAACT1234Z1Z5',
        'state' => 'Gujarat',
        'invoice_prefix' => 'P210-INV',
        'quotation_prefix' => 'P210-QUO',
        'po_prefix' => 'P210-PO',
        'shipment_prefix' => 'P210-SHP',
        'is_active' => true,
    ]);
}

function p210User(Tenant $tenant, string $roleName = 'OWNER'): User
{
    $user = User::provision([
        'name' => "{$roleName} P210",
        'email' => strtolower($roleName).'.'.Str::random(8).'@example.com',
        'password' => Hash::make('Password!123'),
    ], [
        'tenant_id' => $tenant->id,
        'role' => $roleName,
        'is_active' => true,
    ]);

    Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    $user->syncRoles([$roleName]);
    $tenant->users()->syncWithoutDetaching([$user->id => ['role' => $roleName, 'is_default' => true]]);

    return $user;
}

test('tailwind play cdn and dead search overlays are replaced by vite build assets across layouts', function () {
    $layoutFiles = [
        resource_path('views/layouts/app.blade.php'),
        resource_path('views/layouts/guest.blade.php'),
        resource_path('views/products/share.blade.php'),
        resource_path('views/credit_debit_notes/print.blade.php'),
    ];

    foreach ($layoutFiles as $file) {
        $content = file_get_contents($file);
        expect($content)->not->toContain('cdn.tailwindcss.com');
        expect($content)->toContain('@vite(');
    }

    $appLayout = file_get_contents(resource_path('views/layouts/app.blade.php'));
    expect($appLayout)->not->toContain('function searchModal(');
    expect($appLayout)->not->toContain('isSearchOpen');
    expect($appLayout)->not->toContain('chart.umd.min.js');

    expect(file_exists(public_path('build/manifest.json')))->toBeTrue();
    $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
    expect($manifest)->toHaveKeys(['resources/css/app.css', 'resources/js/app.js']);

    $tenant = p210Tenant('UI');
    $owner = p210User($tenant, 'OWNER');

    $this->actingAs($owner)->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('cdn.tailwindcss.com', false)
        ->assertSee('chart.umd.min.js', false)
        ->assertSee(route('quotations.index'), false)
        ->assertSee(route('samples.index'), false)
        ->assertSee(route('production.index'), false)
        ->assertSee(route('tasks.index'), false)
        ->assertSee(route('vendors.index'), false);

    $this->actingAs($owner)->get(route('orders.index'))
        ->assertOk()
        ->assertDontSee('cdn.tailwindcss.com', false)
        ->assertDontSee('chart.umd.min.js', false);
});

test('task lifecycle supports edit snooze delete priority filtering and enforces rbac and tenant isolation', function () {
    $tenantA = p210Tenant('TaskA');
    $salesA = p210User($tenantA, 'SALES');
    $viewerA = p210User($tenantA, 'VIEWER');

    $tenantB = p210Tenant('TaskB');
    $ownerB = p210User($tenantB, 'OWNER');

    $customerA = TenantManager::runAsTenant($tenantA, fn () => Customer::create([
        'tenant_id' => $tenantA->id,
        'customer_code' => 'CUST-TSK-1',
        'company_name' => 'Kutch Agro Exports',
    ]));

    $task = TenantManager::runAsTenant($tenantA, fn () => FollowupTask::create([
        'tenant_id' => $tenantA->id,
        'customer_id' => $customerA->id,
        'type' => 'SALES_FOLLOWUP',
        'reason' => 'Initial quotation followup',
        'next_action' => 'Call procurement head',
        'priority' => 'MEDIUM',
        'due_date' => Carbon::today()->addDay(),
        'status' => 'PENDING',
    ]));

    // Viewer blocked from update, snooze, and delete
    $this->actingAs($viewerA)->post(route('tasks.update', $task->id), [
        'reason' => 'Blocked',
        'next_action' => 'Blocked',
        'priority' => 'HIGH',
        'due_date' => Carbon::today()->addDays(2)->toDateString(),
    ])->assertForbidden();

    $this->actingAs($viewerA)->post(route('tasks.snooze', $task->id), [
        'snooze_days' => 3,
    ])->assertForbidden();

    $this->actingAs($viewerA)->post(route('tasks.destroy', $task->id))
        ->assertForbidden();

    // Cross-tenant user blocked with 404
    $this->actingAs($ownerB)->post(route('tasks.update', $task->id), [
        'reason' => 'Hijack',
        'next_action' => 'Hijack',
        'priority' => 'URGENT',
        'due_date' => Carbon::today()->addDays(2)->toDateString(),
    ])->assertNotFound();

    $this->actingAs($ownerB)->post(route('tasks.snooze', $task->id), [
        'snooze_days' => 5,
    ])->assertNotFound();

    $this->actingAs($ownerB)->post(route('tasks.destroy', $task->id))
        ->assertNotFound();

    // Authorized SALES update
    $this->actingAs($salesA)->post(route('tasks.update', $task->id), [
        'reason' => 'Revised rate discussion',
        'next_action' => 'Send updated PI',
        'priority' => 'URGENT',
        'due_date' => Carbon::today()->addDays(2)->toDateString(),
    ])->assertRedirect();

    $task->refresh();
    expect($task->reason)->toBe('Revised rate discussion');
    expect($task->next_action)->toBe('Send updated PI');
    expect($task->priority)->toBe('URGENT');

    // Authorized SALES snooze
    $snoozeTarget = Carbon::today()->addDays(5)->toDateString();
    $this->actingAs($salesA)->post(route('tasks.snooze', $task->id), [
        'snooze_until' => $snoozeTarget,
    ])->assertRedirect();

    $task->refresh();
    expect($task->snooze_until?->toDateString())->toBe($snoozeTarget);
    expect($task->due_date?->toDateString())->toBe($snoozeTarget);

    // Priority & Snoozed filter views
    $this->actingAs($salesA)->get(route('tasks.index', ['status' => 'SNOOZED', 'priority' => 'URGENT']))
        ->assertOk()
        ->assertSee('Revised rate discussion');

    $this->actingAs($salesA)->get(route('tasks.index', ['status' => 'PENDING', 'priority' => 'LOW']))
        ->assertOk()
        ->assertDontSee('Revised rate discussion');

    // Authorized SALES delete
    $this->actingAs($salesA)->post(route('tasks.destroy', $task->id))
        ->assertRedirect();

    expect(FollowupTask::where('tenant_id', $tenantA->id)->find($task->id))->toBeNull();
});

test('remaining high-volume index endpoints paginate safely while keeping search and full-dataset metrics intact', function () {
    $tenant = p210Tenant('Page');
    $owner = p210User($tenant, 'OWNER');

    TenantManager::runAsTenant($tenant, function () use ($tenant) {
        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => 'CUST-PAGE-1',
            'company_name' => 'Pagination Buyer Co',
            'state' => 'Gujarat',
        ]);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'product_code' => 'SKU-PG-01',
            'product_name' => 'Dehydrated Garlic Granules',
            'uom' => 'KG',
            'standard_rate' => 150,
            'tax_rate' => 5,
            'is_active' => true,
        ]);

        for ($i = 1; $i <= 30; $i++) {
            Vendor::create([
                'tenant_id' => $tenant->id,
                'vendor_code' => sprintf('VEN-%03d', $i),
                'company_name' => sprintf('Vendor %02d Enterprises', $i),
                'state' => 'Gujarat',
            ]);

            Transporter::create([
                'tenant_id' => $tenant->id,
                'transporter_name' => sprintf('Transporter %02d Logistics', $i),
                'state' => 'Gujarat',
                'is_active' => true,
            ]);

            FollowupTask::create([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'type' => 'SALES_FOLLOWUP',
                'reason' => sprintf('Followup Task #%02d', $i),
                'next_action' => 'Follow up',
                'priority' => 'HIGH',
                'due_date' => Carbon::today()->addDays($i),
                'status' => 'PENDING',
            ]);

            Quotation::create([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'quotation_number' => sprintf('QUO-%03d', $i),
                'recipient_company' => $customer->company_name,
                'quotation_date' => Carbon::today()->subDays($i),
                'valid_until' => Carbon::today()->addDays(15),
                'subtotal' => 1000,
                'tax_rate' => 5,
                'tax_amount' => 50,
                'total_amount' => 1050,
                'status' => 'SENT',
            ]);

            Sample::create([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'sample_number' => sprintf('SMP-%03d', $i),
                'quantity' => 2,
                'uom' => 'KG',
                'delivery_status' => 'DISPATCHED',
                'trial_status' => 'Pending',
            ]);

            $order = SalesOrder::create([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'order_number' => sprintf('SO-PG-%03d', $i),
                'po_number' => sprintf('PO-PG-%03d', $i),
                'order_date' => Carbon::today()->subDays($i),
                'total_amount' => 1000,
                'status' => 'PENDING',
            ]);
            SalesOrderItem::create([
                'tenant_id' => $tenant->id,
                'sales_order_id' => $order->id,
                'product_id' => $product->id,
                'order_qty' => 10,
                'shipped_qty' => 0,
                'balance_qty' => 10,
                'rate' => 100,
                'order_value' => 1000,
            ]);

            CommercialShipment::create([
                'tenant_id' => $tenant->id,
                'sales_order_id' => $order->id,
                'shipment_number' => sprintf('SHP-PG-%03d', $i),
                'lr_number' => sprintf('LR-PG-%03d', $i),
                'shipment_date' => Carbon::today()->subDays($i),
                'transporter' => 'Patel Freight',
                'status' => 'IN_TRANSIT',
            ]);

            Invoice::create([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer->id,
                'sales_order_id' => $order->id,
                'invoice_number' => sprintf('INV-PG-%03d', $i),
                'invoice_date' => Carbon::today()->subDays($i),
                'due_date' => Carbon::today()->addDays(15),
                'material_subtotal' => 1000,
                'freight_amount' => 0,
                'taxable_amount' => 1000,
                'tax_amount' => 50,
                'total_amount' => 1050,
                'amount_received' => 0,
                'balance_due' => 1050,
                'status' => 'ISSUED',
            ]);
        }
    });

    $this->actingAs($owner)->get(route('vendors.index'))
        ->assertOk()
        ->assertViewHas('vendors', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30);

    $this->actingAs($owner)->get(route('vendors.index', ['q' => 'Vendor 30']))
        ->assertOk()
        ->assertSee('Vendor 30 Enterprises');

    $this->actingAs($owner)->get(route('transporters.index'))
        ->assertOk()
        ->assertViewHas('transporters', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30);

    $this->actingAs($owner)->get(route('tasks.index'))
        ->assertOk()
        ->assertViewHas('tasks', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30);

    $this->actingAs($owner)->get(route('quotations.index'))
        ->assertOk()
        ->assertViewHas('quotations', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30);

    $this->actingAs($owner)->get(route('samples.index'))
        ->assertOk()
        ->assertViewHas('samples', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30);

    $this->actingAs($owner)->get(route('orders.index'))
        ->assertOk()
        ->assertViewHas('orders', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30)
        ->assertViewHas('totalOrdersCount', 30)
        ->assertViewHas('totalCommittedValue', 30000.0);

    $this->actingAs($owner)->get(route('shipments.index'))
        ->assertOk()
        ->assertViewHas('shipments', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30)
        ->assertViewHas('totalShipmentsCount', 30);

    $this->actingAs($owner)->get(route('invoices.index'))
        ->assertOk()
        ->assertViewHas('invoices', fn ($p) => $p instanceof LengthAwarePaginator && $p->count() === 25 && $p->total() === 30)
        ->assertViewHas('allInvoicesCount', 30)
        ->assertViewHas('totalBilled', 31500.0);

    $this->actingAs($owner)->get(route('organization.team'))
        ->assertOk()
        ->assertViewHas('members', fn ($p) => $p instanceof LengthAwarePaginator && $p->total() === 1);
});

test('dashboard analytics applies product filters consistently and normalizes active funnel percentages', function () {
    $tenant = p210Tenant('Analytics');
    $owner = p210User($tenant, 'OWNER');

    $prodA = TenantManager::runAsTenant($tenant, function () use ($tenant) {
        $customer = Customer::create([
            'tenant_id' => $tenant->id,
            'customer_code' => 'CUST-AN-1',
            'company_name' => 'Analytics Buyer',
            'state' => 'Gujarat',
        ]);

        $prodA = Product::create([
            'tenant_id' => $tenant->id,
            'product_code' => 'SKU-A',
            'product_name' => 'White Onion Flakes',
            'uom' => 'KG',
            'standard_rate' => 200,
            'tax_rate' => 5,
            'is_active' => true,
        ]);

        $prodB = Product::create([
            'tenant_id' => $tenant->id,
            'product_code' => 'SKU-B',
            'product_name' => 'Red Onion Powder',
            'uom' => 'KG',
            'standard_rate' => 150,
            'tax_rate' => 5,
            'is_active' => true,
        ]);

        $invA = Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-AN-A',
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(15),
            'material_subtotal' => 2000,
            'taxable_amount' => 2000,
            'tax_amount' => 100,
            'total_amount' => 2100,
            'amount_received' => 0,
            'balance_due' => 2100,
            'status' => 'ISSUED',
        ]);
        InvoiceItem::create([
            'tenant_id' => $tenant->id,
            'invoice_id' => $invA->id,
            'product_id' => $prodA->id,
            'quantity' => 10,
            'rate' => 200,
            'amount' => 2000,
        ]);

        $invB = Invoice::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'invoice_number' => 'INV-AN-B',
            'invoice_date' => Carbon::today(),
            'due_date' => Carbon::today()->addDays(15),
            'material_subtotal' => 1500,
            'taxable_amount' => 1500,
            'tax_amount' => 75,
            'total_amount' => 1575,
            'amount_received' => 0,
            'balance_due' => 1575,
            'status' => 'ISSUED',
        ]);
        InvoiceItem::create([
            'tenant_id' => $tenant->id,
            'invoice_id' => $invB->id,
            'product_id' => $prodB->id,
            'quantity' => 10,
            'rate' => 150,
            'amount' => 1500,
        ]);

        Lead::create(['tenant_id' => $tenant->id, 'company_name' => 'L1', 'stage' => 'LEAD', 'estimated_value' => 1000]);
        Lead::create(['tenant_id' => $tenant->id, 'company_name' => 'L2', 'stage' => 'WON', 'estimated_value' => 2000]);
        Lead::create(['tenant_id' => $tenant->id, 'company_name' => 'L3', 'stage' => 'LOST', 'estimated_value' => 5000]);

        return $prodA;
    });

    $filtered = $this->actingAs($owner)
        ->getJson(route('dashboard.analytics', [
            'period' => 'all',
            'product_id' => (string) $prodA->id,
        ]))
        ->assertOk()
        ->json();

    // Top KPI remains locked to lifetime total sales & AR, while period/chart datasets filter to product A
    expect((float) $filtered['kpis']['total_sales'])->toBe(2100.0);
    expect((float) $filtered['kpis']['all_time_sales'])->toBe(3675.0);
    expect($filtered['top_products']['items'])->toHaveCount(1);
    expect($filtered['top_products']['items'][0]['product_id'])->toBe($prodA->id);
    expect((float) array_sum($filtered['monthly_sales']['values']))->toBe(2100.0);
    expect((float) array_sum($filtered['collections_vs_outstanding']['invoiced']))->toBe(2100.0);

    // Funnel counts active+won stages cleanly (2 leads, 1 lost) and shares sum to 100%
    expect($filtered['pipeline_funnel']['total_leads_count'])->toBe(2);
    expect($filtered['pipeline_funnel']['lost_leads_count'])->toBe(1);
    $shareSum = (float) array_sum(array_column($filtered['pipeline_funnel']['stages'], 'share_pct'));
    expect($shareSum)->toBe(100.0);
});

test('master workbook exports eight tenant-isolated chunked query sheets and smtp timeout is bounded', function () {
    $workbook = new MasterWorkbookExport;
    $sheets = $workbook->sheets();

    expect($sheets)->toHaveCount(8);
    expect($sheets[0])->toBeInstanceOf(CustomersExport::class);
    expect($sheets[1])->toBeInstanceOf(ProductsExport::class);
    expect($sheets[2])->toBeInstanceOf(QuotationsExport::class);
    expect($sheets[3])->toBeInstanceOf(SalesOrdersExport::class);
    expect($sheets[4])->toBeInstanceOf(ShipmentsExport::class);
    expect($sheets[5])->toBeInstanceOf(InvoicesExport::class);
    expect($sheets[6])->toBeInstanceOf(CreditDebitNotesExport::class);
    expect($sheets[7])->toBeInstanceOf(PurchaseOrdersExport::class);

    foreach ($sheets as $sheet) {
        expect($sheet)->toBeInstanceOf(FromQuery::class);
        expect($sheet)->toBeInstanceOf(WithCustomChunkSize::class);
        expect($sheet->chunkSize())->toBe(500);
    }

    $tenantA = p210Tenant('ExpA');
    $tenantB = p210Tenant('ExpB');

    $poA = TenantManager::runAsTenant($tenantA, function () use ($tenantA) {
        $vendorA = Vendor::create([
            'tenant_id' => $tenantA->id,
            'vendor_code' => 'VEN-EXP-A',
            'company_name' => '=CMD("calc") Supplier',
        ]);

        return PurchaseOrder::create([
            'tenant_id' => $tenantA->id,
            'vendor_id' => $vendorA->id,
            'po_number' => '=PO-101',
            'po_date' => Carbon::today(),
            'subtotal' => 500,
            'tax_amount' => 25,
            'total_amount' => 525,
            'status' => 'ISSUED',
        ]);
    });

    TenantManager::runAsTenant($tenantB, function () use ($tenantB) {
        $vendorB = Vendor::create([
            'tenant_id' => $tenantB->id,
            'vendor_code' => 'VEN-EXP-B',
            'company_name' => 'Secret B Supplier',
        ]);

        PurchaseOrder::create([
            'tenant_id' => $tenantB->id,
            'vendor_id' => $vendorB->id,
            'po_number' => 'PO-B-999',
            'po_date' => Carbon::today(),
            'subtotal' => 900,
            'tax_amount' => 45,
            'total_amount' => 945,
            'status' => 'ISSUED',
        ]);
    });

    TenantManager::runAsTenant($tenantA, function () use ($poA) {
        $rows = (new PurchaseOrdersExport)->query()->get();
        expect($rows)->toHaveCount(1);
        expect($rows->first()->id)->toBe($poA->id);

        $mapped = (new PurchaseOrdersExport)->map($rows->first());
        expect($mapped[0])->toBe("'=PO-101");
        expect($mapped[2])->toBe("'=CMD(\"calc\") Supplier");
    });

    expect(config('mail.mailers.smtp.timeout'))->toBeInt()->toBeGreaterThan(0);

    // Ensure quotation/C-D note imports compile cleanly with export types
    expect(class_exists(CreditDebitNote::class))->toBeTrue();
});
