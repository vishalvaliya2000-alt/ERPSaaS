<?php

use App\Livewire\Common\CommandPalette;
use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\CreditDebitNote;
use App\Models\CreditDebitNoteItem;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionBatch;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantManager;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::firstOrCreate(
        ['slug' => 'phase24-test-tenant'],
        [
            'name' => 'Phase 2.4 Agro Exports',
            'state' => 'Gujarat',
            'tax_id_number' => '24AAACP2424F1Z5',
            'quotation_prefix' => 'QUO24',
            'is_active' => true,
        ]
    );

    $this->user = User::where('email', 'phase24_admin@example.com')->first();
    if (! $this->user) {
        $this->user = User::provision([
            'name' => 'Phase 2.4 Admin',
            'email' => 'phase24_admin@example.com',
            'password' => bcrypt('password123'),
        ], [
            'tenant_id' => $this->tenant->id,
            'role' => 'ADMIN',
            'is_active' => true,
        ]);
    }
    $this->user->forceFill([
        'tenant_id' => $this->tenant->id,
        'role' => 'ADMIN',
        'is_active' => true,
    ])->save();
    $this->user->syncRoles(['ADMIN']);

    TenantManager::setTenant($this->tenant);

    $this->categoryCustom = ProductCategory::firstOrCreate(
        ['tenant_id' => $this->tenant->id, 'slug' => 'specialty-spices'],
        ['name' => 'Specialty Blends']
    );

    $this->customer = Customer::create([
        'tenant_id' => $this->tenant->id,
        'company_name' => 'SpiceCraft Global Ltd',
        'customer_code' => 'CUST-P24-'.rand(1000, 9999),
        'primary_contact_person' => 'Rohan Mehta',
        'primary_phone' => '9876543210',
        'primary_email' => 'rohan@spicecraft.test',
        'city' => 'Ahmedabad',
        'state' => 'Gujarat',
        'gst_number' => '24BBBBB1111Z1Z2',
        'payment_terms_days' => 30,
    ]);

    $this->product = Product::create([
        'tenant_id' => $this->tenant->id,
        'product_code' => 'P24-GP-'.rand(100, 999),
        'product_name' => 'Dehydrated Garlic Powder 100 Mesh',
        'category_id' => $this->categoryCustom->id,
        'standard_rate' => 120.00,
        'tax_rate' => 5.00,
        'uom' => 'KG',
    ]);

    $this->productTwo = Product::create([
        'tenant_id' => $this->tenant->id,
        'product_code' => 'P24-OF-'.rand(100, 999),
        'product_name' => 'Dehydrated White Onion Flakes',
        'category_id' => $this->categoryCustom->id,
        'standard_rate' => 150.00,
        'tax_rate' => 12.00,
        'uom' => 'KG',
    ]);
});

test('CommandPalette searches shipments without missing relation crash, respects tenant isolation, and uses dynamic Escape binding', function () {
    $otherTenant = Tenant::create([
        'name' => 'Other Tenant Co',
        'slug' => 'other-p24-'.rand(100, 999),
        'is_active' => true,
    ]);

    $order = SalesOrder::create([
        'tenant_id' => $this->tenant->id,
        'order_number' => 'SO-CMD-001',
        'po_number' => 'PO-CMD-001',
        'customer_id' => $this->customer->id,
        'order_date' => Carbon::today(),
        'subtotal' => 12000,
        'total_amount' => 12000,
        'status' => 'CONFIRMED',
    ]);

    $soItem = SalesOrderItem::create([
        'tenant_id' => $this->tenant->id,
        'sales_order_id' => $order->id,
        'product_id' => $this->product->id,
        'order_qty' => 100,
        'rate' => 120,
        'order_value' => 12000,
        'shipped_qty' => 100,
        'balance_qty' => 0,
        'status' => 'COMPLETED',
    ]);

    $shipment = CommercialShipment::create([
        'tenant_id' => $this->tenant->id,
        'shipment_number' => 'SHP-CMD-99',
        'sales_order_id' => $order->id,
        'lr_number' => 'LR-UNIQUE-9988',
        'transporter' => 'Omega Logistics',
        'destination' => 'Mundra Port',
        'shipment_date' => Carbon::today(),
        'status' => 'DISPATCHED',
    ]);

    CommercialShipmentItem::create([
        'tenant_id' => $this->tenant->id,
        'commercial_shipment_id' => $shipment->id,
        'sales_order_item_id' => $soItem->id,
        'quantity' => 100,
        'unit_value' => 120,
        'total_value' => 12000,
    ]);

    TenantManager::runAsTenant($otherTenant, function () use ($otherTenant) {
        $otherCust = Customer::create([
            'tenant_id' => $otherTenant->id,
            'company_name' => 'Secret CrossTenant LR Buyer',
            'customer_code' => 'CUST-OT-'.rand(100, 999),
        ]);

        $otherOrder = SalesOrder::create([
            'tenant_id' => $otherTenant->id,
            'order_number' => 'SO-OTHER-LR99',
            'po_number' => 'PO-OTHER',
            'customer_id' => $otherCust->id,
            'order_date' => Carbon::today(),
            'subtotal' => 5000,
            'total_amount' => 5000,
            'status' => 'CONFIRMED',
        ]);

        CommercialShipment::create([
            'tenant_id' => $otherTenant->id,
            'shipment_number' => 'SHP-OTHER-9988',
            'sales_order_id' => $otherOrder->id,
            'lr_number' => 'LR-UNIQUE-SECRET',
            'transporter' => 'Omega Logistics',
            'destination' => 'Delhi',
            'shipment_date' => Carbon::today(),
            'status' => 'DISPATCHED',
        ]);
    });

    $component = Livewire::actingAs($this->user)
        ->test(CommandPalette::class)
        ->call('open')
        ->set('query', 'LR-UNIQUE')
        ->assertSee('LR-UNIQUE-9988')
        ->assertDontSee('LR-UNIQUE-SECRET');

    expect($component->html())->toContain('$wire.isOpen');
    expect($component->html())->not->toContain('@js(');

    // Search by customer name through salesOrder.customer without N+1 or missing relation exception
    Livewire::actingAs($this->user)
        ->test(CommandPalette::class)
        ->call('open')
        ->set('query', 'SpiceCraft')
        ->assertSee('LR-UNIQUE-9988')
        ->assertSee('SO-CMD-001');
});

test('Quotation supports multi-item custom tax creation, customer linking on convert, and blocks duplicate conversion', function () {
    $this->actingAs($this->user)->get(route('quotations.index'))->assertOk();

    // 1. Create a multi-item unlinked quotation with 12% GST
    $res = $this->actingAs($this->user)->post(route('quotations.store'), [
        'recipient_company' => 'Future Prospect Foods',
        'recipient_name' => 'Meera Patel',
        'tax_rate' => 12,
        'payment_terms' => '45 Days Credit',
        'items' => [
            [
                'product_id' => $this->product->id,
                'quantity' => 100,
                'rate' => 120,
                'packaging' => '25 KG Kraft Bag',
            ],
            [
                'product_id' => $this->productTwo->id,
                'quantity' => 50,
                'rate' => 150,
                'packaging' => '20 KG Carton',
            ],
        ],
    ]);

    $quotation = Quotation::with('items')->latest('id')->first();
    $res->assertRedirect(route('quotations.show', $quotation->id));

    // Expected math: (100*120) + (50*150) = 12000 + 7500 = 19500; tax 12% = 2340; total = 21840
    expect((float) $quotation->subtotal)->toBe(19500.00);
    expect((float) $quotation->tax_rate)->toBe(12.00);
    expect((float) $quotation->tax_amount)->toBe(2340.00);
    expect((float) $quotation->total_amount)->toBe(21840.00);
    expect($quotation->items)->toHaveCount(2);

    // Verify dynamic GST rate label renders on show page along with customer selector for unlinked convert
    $showRes = $this->actingAs($this->user)->get(route('quotations.show', $quotation->id));
    $showRes->assertOk()->assertSee('GST (12%):')->assertSee('name="customer_id"', false);

    // 2. Converting without customer_id fails cleanly with zero orders created
    $this->actingAs($this->user)->post(route('quotations.convert', $quotation->id))
        ->assertSessionHas('error');
    expect(SalesOrder::where('tenant_id', $this->tenant->id)->count())->toBe(0);

    // 3. Converting WITH valid customer_id succeeds atomically and copies items + totals
    $this->actingAs($this->user)->post(route('quotations.convert', $quotation->id), [
        'customer_id' => $this->customer->id,
    ])->assertRedirect(route('orders.index'));

    $quotation->refresh();
    expect($quotation->status)->toBe('ACCEPTED');
    expect((int) $quotation->customer_id)->toBe($this->customer->id);

    $orders = SalesOrder::with('items')->where('tenant_id', $this->tenant->id)->get();
    expect($orders)->toHaveCount(1);
    $so = $orders->first();
    expect((float) $so->subtotal)->toBe(19500.00);
    expect((float) $so->tax_amount)->toBe(2340.00);
    expect((float) $so->total_amount)->toBe(21840.00);
    expect($so->items)->toHaveCount(2);

    // 4. Re-converting the already ACCEPTED quotation is strictly blocked (idempotent protection)
    $this->actingAs($this->user)->post(route('quotations.convert', $quotation->id), [
        'customer_id' => $this->customer->id,
    ])->assertSessionHas('error');

    expect(SalesOrder::where('tenant_id', $this->tenant->id)->count())->toBe(1);
});

test('Quotation conversion rolls back cleanly when quotation has zero line items', function () {
    $emptyQuote = Quotation::create([
        'tenant_id' => $this->tenant->id,
        'quotation_number' => 'QUO-EMPTY-01',
        'quotation_date' => Carbon::today(),
        'valid_until' => Carbon::today()->addDays(14),
        'customer_id' => $this->customer->id,
        'recipient_company' => $this->customer->company_name,
        'subtotal' => 1000,
        'tax_rate' => 5,
        'tax_amount' => 50,
        'total_amount' => 1050,
        'status' => 'SENT',
    ]);

    $this->actingAs($this->user)->post(route('quotations.convert', $emptyQuote->id))
        ->assertSessionHas('error');

    expect($emptyQuote->fresh()->status)->toBe('SENT');
    expect(SalesOrder::where('po_number', 'PO-QUO-EMPTY-01')->exists())->toBeFalse();
});

test('Invoice creation and edit persist other_charges and gst_rate, regenerate official PDF, and support decimal receipts', function () {
    $order = SalesOrder::create([
        'tenant_id' => $this->tenant->id,
        'order_number' => 'SO-INV24-01',
        'po_number' => 'PO-INV24-01',
        'customer_id' => $this->customer->id,
        'order_date' => Carbon::today(),
        'subtotal' => 20000.00,
        'tax_amount' => 0.00,
        'total_amount' => 20000.00,
        'balance_amount' => 20000.00,
        'status' => 'CONFIRMED',
    ]);

    // 1. Create Invoice with freight + other_charges + 12% GST
    $createRes = $this->actingAs($this->user)->post(route('invoices.store'), [
        'customer_id' => $this->customer->id,
        'sales_order_id' => $order->id,
        'invoice_number' => 'INV-P24-001',
        'invoice_date' => Carbon::today()->format('Y-m-d'),
        'material_subtotal' => 10000.00,
        'freight_amount' => 500.00,
        'other_charges' => 250.50,
        'gst_rate' => 12,
    ]);
    $createRes->assertRedirect(route('invoices.index'));

    $invoice = Invoice::where('invoice_number', 'INV-P24-001')->firstOrFail();
    // Taxable = 10000 + 500 + 250.50 = 10750.50; 12% GST = 1290.06; Total = 12040.56
    expect((float) $invoice->material_subtotal)->toBe(10000.00);
    expect((float) $invoice->freight_amount)->toBe(500.00);
    expect((float) $invoice->other_charges)->toBe(250.50);
    expect((float) $invoice->subtotal)->toBe(10750.50);
    expect((float) $invoice->gst_rate)->toBe(12.00);
    expect((float) $invoice->gst_amount)->toBe(1290.06);
    expect((float) $invoice->total_amount)->toBe(12040.56);
    expect((float) $this->customer->fresh()->outstanding_amount)->toBe(12040.56);
    expect((float) $this->customer->fresh()->total_revenue)->toBe(12040.56);

    // Verify SalesOrder::totalInvoicedAmount tracks material_subtotal (10,000) rather than subtotal (10,750.50)
    expect($order->fresh()->totalInvoicedAmount())->toBe(10000.00);
    expect($order->fresh()->remainingInvoicableAmount())->toBe(10000.00);

    // Verify official PDF BusinessDocument v1 created and PDF view includes Other / Insurance Charges
    $doc = BusinessDocument::where('invoice_id', $invoice->id)->firstOrFail();
    expect($doc->current_version)->toBe(1);
    $pdfHtml = view('invoices.pdf', ['invoice' => $invoice->fresh(['customer', 'items']), 'tenant' => $this->tenant])->render();
    expect($pdfHtml)->toContain('Other / Insurance Charges')->toContain('250.50')->toContain('12,040.56');

    // 2. Edit Invoice before payment: update material_subtotal, freight_amount, other_charges, gst_rate
    $editRes = $this->actingAs($this->user)->post(route('invoices.update', $invoice->id), [
        'invoice_number' => 'INV-P24-001',
        'invoice_date' => Carbon::today()->format('Y-m-d'),
        'material_subtotal' => 12000.00,
        'freight_amount' => 600.00,
        'other_charges' => 400.00,
        'gst_rate' => 5,
        'notes' => 'Revised terms & insurance charge',
    ]);
    $editRes->assertRedirect(route('invoices.index'));

    $invoice->refresh();
    // Taxable = 12000 + 600 + 400 = 13000; 5% GST = 650; Total = 13650
    expect((float) $invoice->material_subtotal)->toBe(12000.00);
    expect((float) $invoice->freight_amount)->toBe(600.00);
    expect((float) $invoice->other_charges)->toBe(400.00);
    expect((float) $invoice->subtotal)->toBe(13000.00);
    expect((float) $invoice->gst_rate)->toBe(5.00);
    expect((float) $invoice->gst_amount)->toBe(650.00);
    expect((float) $invoice->total_amount)->toBe(13650.00);
    expect((float) $this->customer->fresh()->outstanding_amount)->toBe(13650.00);
    expect((float) $this->customer->fresh()->total_revenue)->toBe(13650.00);

    // Official PDF document must be regenerated as v2 with new totals
    $doc->refresh();
    expect($doc->current_version)->toBe(2);
    expect((float) $doc->total_amount)->toBe(13650.00);

    // 3. Check Edit modal & Receipt modal HTML fixes (material_subtotal field + decimal step="0.01")
    $indexHtml = $this->actingAs($this->user)->get(route('invoices.index'))->assertOk()->getContent();
    expect($indexHtml)->toContain('name="material_subtotal"')
        ->not->toContain('name="subtotal_amount"')
        ->toContain('step="0.01"');

    // 4. Record decimal partial receipt, overpayment rejection, and final settlement
    $this->actingAs($this->user)->post(route('invoices.receipt'), [
        'invoice_id' => $invoice->id,
        'receipt_date' => Carbon::today()->format('Y-m-d'),
        'amount_received' => 5000.45,
        'payment_mode' => 'NEFT',
    ])->assertRedirect(route('invoices.index'));

    $invoice->refresh();
    expect($invoice->status)->toBe('PART_PAID');
    expect((float) $invoice->amount_received)->toBe(5000.45);
    expect((float) $invoice->balance_due)->toBe(8649.55);
    expect((float) $this->customer->fresh()->outstanding_amount)->toBe(8649.55);

    // Editing settled/part-paid invoice must be rejected
    $this->actingAs($this->user)->post(route('invoices.update', $invoice->id), [
        'invoice_number' => 'INV-P24-001',
        'invoice_date' => Carbon::today()->format('Y-m-d'),
        'material_subtotal' => 9000.00,
    ])->assertSessionHas('error');
    expect((float) $invoice->fresh()->total_amount)->toBe(13650.00);

    // Overpayment beyond remaining balance must be rejected
    $this->actingAs($this->user)->post(route('invoices.receipt'), [
        'invoice_id' => $invoice->id,
        'receipt_date' => Carbon::today()->format('Y-m-d'),
        'amount_received' => 9000.00,
        'payment_mode' => 'UPI',
    ])->assertSessionHas('error');

    // Final decimal receipt closes invoice cleanly
    $this->actingAs($this->user)->post(route('invoices.receipt'), [
        'invoice_id' => $invoice->id,
        'receipt_date' => Carbon::today()->format('Y-m-d'),
        'amount_received' => 8649.55,
        'payment_mode' => 'RTGS',
    ])->assertRedirect(route('invoices.index'));

    $invoice->refresh();
    expect($invoice->status)->toBe('PAID');
    expect((float) $invoice->adjusted_balance_due)->toBe(0.00);
    expect((float) $this->customer->fresh()->outstanding_amount)->toBe(0.00);
});

test('OrderController::update preserves ADVANCE_PENDING status, blocks revision below invoiced value, and orders.index retains old() items', function () {
    $order = SalesOrder::create([
        'tenant_id' => $this->tenant->id,
        'order_number' => 'SO-ADV-P24',
        'po_number' => 'PO-ADV-P24',
        'customer_id' => $this->customer->id,
        'order_date' => Carbon::today(),
        'subtotal' => 10000.00,
        'total_amount' => 10000.00,
        'advance_required' => 4000.00,
        'advance_received' => 1000.00,
        'balance_amount' => 9000.00,
        'status' => 'ADVANCE_PENDING',
    ]);

    $item = SalesOrderItem::create([
        'tenant_id' => $this->tenant->id,
        'sales_order_id' => $order->id,
        'product_id' => $this->product->id,
        'order_qty' => 100,
        'rate' => 100,
        'order_value' => 10000.00,
        'shipped_qty' => 0,
        'balance_qty' => 100,
        'status' => 'PENDING',
    ]);

    // 1. Update quantity before any shipment while advance_received (1000) < advance_required (4000)
    $this->actingAs($this->user)->post(route('orders.update', $order->id), [
        'po_number' => 'PO-ADV-P24',
        'order_date' => Carbon::today()->format('Y-m-d'),
        'advance_required' => 4000.00,
        'revision_reason' => 'Qty bumped to 120kg',
        'items' => [
            [
                'id' => $item->id,
                'product_id' => $this->product->id,
                'order_qty' => 120,
                'rate' => 100,
            ],
        ],
    ])->assertRedirect(route('orders.index'));

    $order->refresh();
    expect($order->status)->toBe('ADVANCE_PENDING');
    expect((float) $order->total_amount)->toBe(12000.00);
    expect((float) $order->balance_amount)->toBe(11000.00);

    // 2. Once partially invoiced for 9000, reducing PO value below 9000 is blocked
    Invoice::create([
        'tenant_id' => $this->tenant->id,
        'invoice_number' => 'INV-LOCK-P24',
        'customer_id' => $this->customer->id,
        'sales_order_id' => $order->id,
        'invoice_date' => Carbon::today(),
        'due_date' => Carbon::today()->addDays(30),
        'material_subtotal' => 9000.00,
        'subtotal' => 9000.00,
        'gst_rate' => 5.00,
        'gst_amount' => 450.00,
        'total_amount' => 9450.00,
        'amount_received' => 0,
        'balance_due' => 9450.00,
        'status' => 'ISSUED',
    ]);

    $this->actingAs($this->user)->post(route('orders.update', $order->id), [
        'po_number' => 'PO-ADV-P24',
        'order_date' => Carbon::today()->format('Y-m-d'),
        'items' => [
            [
                'id' => $item->id,
                'product_id' => $this->product->id,
                'order_qty' => 50,
                'rate' => 100,
            ],
        ],
    ])->assertSessionHas('error');
    expect((float) $order->fresh()->total_amount)->toBe(12000.00);

    // 3. Duplicate PO prompt reopens orders.index retaining submitted line items & order fields (UI-C04)
    $dupRes = $this->actingAs($this->user)
        ->from(route('orders.index'))
        ->followingRedirects()
        ->post(route('orders.store'), [
            'customer_id' => $this->customer->id,
            'po_number' => 'PO-ADV-P24',
            'order_date' => '2026-12-15',
            'payment_terms' => '45 Days Custom',
            'notes' => 'Keep my notes',
            'items' => [
                ['product_id' => $this->product->id, 'order_qty' => 777, 'rate' => 145],
            ],
        ]);

    $dupHtml = $dupRes->assertOk()->getContent();
    expect($dupHtml)->toContain('Keep my notes')
        ->toContain('45 Days Custom')
        ->toContain('2026-12-15')
        ->toContain('777')
        ->toContain('primary_contact_person')
        ->not->toContain('+919826011223');
});

test('AssistantController, Credit/Debit Note print, Product tax/category, Samples, Production, Tasks/QuickAdd, and DailyActionsCommand behave accurately', function () {
    // 1. Product custom tax_rate (including 0%) and category_id preservation on update
    $this->actingAs($this->user)->post(route('products.store'), [
        'product_name' => 'Custom Garlic Extract 0% Exempt',
        'product_code' => 'P24-EXEMPT',
        'category_id' => $this->categoryCustom->id,
        'standard_rate' => 250,
        'tax_rate_percent' => 0,
    ])->assertSessionHas('success');

    $prod = Product::where('product_code', 'P24-EXEMPT')->firstOrFail();
    expect((float) $prod->tax_rate)->toBe(0.00);
    expect($prod->tax_rate_percent)->toBe(0.00);
    expect((int) $prod->category_id)->toBe($this->categoryCustom->id);

    $this->actingAs($this->user)->post(route('products.update', $prod->id), [
        'product_name' => 'Roasted Onion Flakes Special', // would auto-derive "onion" if overwritten
        'standard_rate' => 275,
        'tax_rate_percent' => 12,
    ])->assertSessionHas('success');

    $prod->refresh();
    expect((int) $prod->category_id)->toBe($this->categoryCustom->id);
    expect((float) $prod->tax_rate)->toBe(12.00);

    // 2. products.show includes Share Documents modal HTML wired to share endpoint
    $this->actingAs($this->user)->get(route('products.show', $prod->id))
        ->assertOk()
        ->assertSee('Share Technical Documents')
        ->assertSee(route('products.documents.share.create', $prod->id));

    // 3. Production batch appears on production.index and AssistantController queries work without SQL errors
    $batch = ProductionBatch::create([
        'tenant_id' => $this->tenant->id,
        'batch_number' => 'BATCH-P24-001',
        'product_id' => $this->product->id,
        'production_date' => Carbon::today(),
        'batch_qty' => 2500,
        'available_qty' => 2500,
        'moisture_percentage' => 4.2,
        'sensory_grade' => 'Grade A Export',
        'raw_lot_number' => 'LOT-24',
        'status' => 'QUALITY_APPROVED',
    ]);

    $this->actingAs($this->user)->get(route('production.index'))
        ->assertOk()
        ->assertSee('Production &amp; QA Batch Log', false)
        ->assertSee('BATCH-P24-001')
        ->assertSee('2,500 KG');

    $this->actingAs($this->user)->postJson(route('assistant.query'), [
        'query' => 'Show factory stock and production batches',
    ])->assertOk()
        ->assertJsonPath('details.Batch #BATCH-P24-001', 'Dehydrated Garlic Powder 100 Mesh · Produced: 2,500 KG · Status: QUALITY_APPROVED');

    $this->actingAs($this->user)->postJson(route('assistant.query'), [
        'query' => 'What is the specification and price of Dehydrated Garlic Powder 100 Mesh',
    ])->assertOk()
        ->assertJsonPath('details.Category', 'Specialty Blends')
        ->assertJsonPath('details.SKU / Code', $this->product->product_code);

    $this->actingAs($this->user)->postJson(route('assistant.query'), [
        'query' => 'Tell me customer details about SpiceCraft Global Ltd',
    ])->assertOk()
        ->assertJsonPath('details.GSTIN', '24BBBBB1111Z1Z2');

    // 4. Credit/Debit Note print view shows tax-inclusive total_amount in footer Total column
    $note = CreditDebitNote::create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $this->customer->id,
        'note_type' => 'CREDIT_NOTE',
        'note_number' => 'CN-P24-PRINT',
        'note_date' => Carbon::today(),
        'reason' => 'Quality Allowance',
        'subtotal' => 1000.00,
        'tax_amount' => 50.00,
        'cgst_amount' => 25.00,
        'sgst_amount' => 25.00,
        'igst_amount' => 0.00,
        'is_interstate' => false,
        'total_amount' => 1050.00,
        'status' => 'ISSUED',
    ]);
    CreditDebitNoteItem::create([
        'tenant_id' => $this->tenant->id,
        'credit_debit_note_id' => $note->id,
        'product_id' => $this->product->id,
        'description' => 'Garlic Powder Adjustment',
        'quantity' => 10,
        'uom' => 'KGS',
        'rate' => 100,
        'subtotal' => 1000,
        'tax_rate_percent' => 5,
        'tax_amount' => 50,
        'total_amount' => 1050,
    ]);

    $printHtml = $this->actingAs($this->user)->get(route('credit-debit-notes.print', $note->id))
        ->assertOk()
        ->getContent();
    expect($printHtml)->toContain('1,050.00');

    // 5. SampleController preserves next_action on store and remarks on updateStatus
    $this->actingAs($this->user)->post(route('samples.store'), [
        'customer_id' => $this->customer->id,
        'product_id' => $this->product->id,
        'quantity' => 2.5,
        'next_action' => 'Call QC lab in 3 days',
        'remarks' => 'Urgent trial batch',
    ])->assertSessionHas('success');

    $sample = Sample::latest('id')->firstOrFail();
    expect($sample->next_action)->toBe('Call QC lab in 3 days');

    $this->actingAs($this->user)->post(route('samples.status', $sample->id), [
        'delivery_status' => 'APPROVED',
        'customer_feedback' => 'Passed aroma test',
        'remarks' => 'Updated lab remarks',
    ])->assertSessionHas('success');

    expect($sample->fresh()->remarks)->toBe('Updated lab remarks');

    // 6. GenerateDailyActionsCommand preserves COMPLETED auto-tasks while refreshing PENDING ones
    $completedAutoTask = FollowupTask::create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $this->customer->id,
        'type' => 'PAYMENT_FOLLOWUP',
        'reason' => 'Old settled payment reminder',
        'priority' => 'HIGH',
        'due_date' => Carbon::yesterday(),
        'status' => 'COMPLETED',
        'next_action' => 'Closed',
        'completed_at' => Carbon::yesterday(),
    ]);

    $this->artisan('erp:generate-daily-actions', ['--tenant' => $this->tenant->id])
        ->assertExitCode(0);

    expect(FollowupTask::withoutGlobalScopes()->where('id', $completedAutoTask->id)->exists())->toBeTrue();

    // 7. Tasks & Quick-Add Lead form fixes check
    $tasksHtml = $this->actingAs($this->user)->get(route('tasks.index'))->assertOk()->getContent();
    expect($tasksHtml)->toContain("set-quick-add-tab', 'task'")
        ->toContain('name="next_action"')
        ->not->toContain("quickAddTab = 'task'");
});
