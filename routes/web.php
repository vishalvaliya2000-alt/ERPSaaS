<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CreditDebitNoteController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ExcelController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductDocumentController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\SampleController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ShipmentController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\TransporterController;
use App\Http\Controllers\VendorController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

// -------------------------------------------------------------
// AUTHENTICATED ERP ROUTES (Fortify handles /login, /register, /logout, /two-factor-challenge natively)
// -------------------------------------------------------------
Route::middleware('auth')->group(function () {

    // Admin-only Cache Maintenance
    Route::post('/cache-clear', function () {
        Artisan::call('optimize:clear');
        Artisan::call('config:cache');
        Artisan::call('route:cache');
        Artisan::call('view:cache');
        Artisan::call('event:cache');

        return redirect()->route('dashboard')->with('success', 'Cache cleared!');
    })->middleware('role:OWNER,ADMIN,MANAGING_DIRECTOR')->name('cache.clear');

    // User Profile Security & Settings
    Route::get('/profile', [AuthController::class, 'profile'])->name('profile');
    Route::post('/profile', [AuthController::class, 'updateProfile'])->name('profile.update');
    Route::post('/profile/password', [AuthController::class, 'updatePassword'])->name('profile.password');

    // 1. Dashboard / Action-First Daily Command Center
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/analytics', [DashboardController::class, 'analytics'])->name('dashboard.analytics');
    Route::post('/dashboard/generate-actions', [DashboardController::class, 'generateActions'])->name('dashboard.generate-actions');
    Route::get('/dashboard/daily-digest', [DashboardController::class, 'dailyDigest'])->name('dashboard.daily-digest');

    // Notifications (Tenant & User Scoped)
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');

    // 2. Customer 360 (Create, Show, Edit, Delete, Logo, Docs, Ledger, Reorder Check)
    Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
    Route::post('/customers/{customer}/update', [CustomerController::class, 'update'])->name('customers.update');
    Route::post('/customers/{customer}/delete', [CustomerController::class, 'destroy'])->name('customers.destroy');
    Route::get('/customers/{customer}/logo', [CustomerController::class, 'logo'])->name('customers.logo');
    Route::post('/customers/{customer}/logo', [CustomerController::class, 'updateLogo'])->name('customers.logo.update');
    Route::post('/customers/{customer}/documents', [CustomerController::class, 'storeDocument'])->name('customers.documents.store');
    Route::get('/customers/{customer}/ledger', [CustomerController::class, 'ledger'])->name('customers.ledger');
    Route::get('/customers/{customer}/ledger/export', [CustomerController::class, 'exportLedger'])->name('customers.ledger.export');
    Route::post('/customers/{customer}/reorder-check', [CustomerController::class, 'checkReorder'])->name('customers.reorder.check');

    // 3. CRM / Sales Pipeline & Conversion
    Route::get('/pipeline', [PipelineController::class, 'index'])->name('pipeline.index');
    Route::post('/pipeline', [PipelineController::class, 'store'])->name('pipeline.store');
    Route::post('/pipeline/{lead}/stage', [PipelineController::class, 'updateStage'])->name('pipeline.stage');
    Route::post('/pipeline/{lead}/activity', [PipelineController::class, 'logActivity'])->name('pipeline.activity');
    Route::post('/pipeline/{lead}/convert', [PipelineController::class, 'convertToCustomer'])->name('pipeline.convert');

    // 4. Samples Lifecycle & Evaluation (Create, Edit, Delete)
    Route::get('/samples', [SampleController::class, 'index'])->name('samples.index');
    Route::post('/samples', [SampleController::class, 'store'])->name('samples.store');
    Route::post('/samples/{sample}/status', [SampleController::class, 'updateStatus'])->name('samples.status');
    Route::post('/samples/{sample}/update', [SampleController::class, 'update'])->name('samples.update');
    Route::post('/samples/{sample}/delete', [SampleController::class, 'destroy'])->name('samples.destroy');

    // 5. Quotation Generator (Create, Show, Edit, Delete, Convert)
    Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
    Route::post('/quotations', [QuotationController::class, 'store'])->name('quotations.store');
    Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
    Route::post('/quotations/{quotation}/update', [QuotationController::class, 'update'])->name('quotations.update');
    Route::post('/quotations/{quotation}/delete', [QuotationController::class, 'destroy'])->name('quotations.destroy');
    Route::post('/quotations/{quotation}/convert', [QuotationController::class, 'convert'])->name('quotations.convert');

    // 6. Products Master (Create, Edit, Delete, HSN Lookup, Documents & Media)
    Route::get('/api/hsn-lookup', [ProductController::class, 'hsnLookup'])->name('api.hsn.lookup');
    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    Route::get('/products/{product}', [ProductController::class, 'show'])->name('products.show');
    Route::post('/products/{product}/update', [ProductController::class, 'update'])->name('products.update');
    Route::post('/products/{product}/delete', [ProductController::class, 'destroy'])->name('products.destroy');

    // Product Documents & Media Management
    Route::get('/api/products/{product}/documents', [ProductDocumentController::class, 'getDocuments'])->name('products.documents.api');
    Route::post('/products/{product}/photos/upload', [ProductDocumentController::class, 'uploadPhotos'])->name('products.photos.upload');
    Route::post('/products/{product}/documents/upload', [ProductDocumentController::class, 'uploadDocument'])->name('products.documents.upload');
    Route::post('/products/{product}/photos/{productDocument}/set-primary', [ProductDocumentController::class, 'setPrimaryPhoto'])->name('products.photos.set-primary');
    Route::post('/products/{product}/photos/reorder', [ProductDocumentController::class, 'reorderPhotos'])->name('products.photos.reorder');
    Route::post('/products/{product}/documents/{productDocument}/toggle-latest', [ProductDocumentController::class, 'toggleLatest'])->name('products.documents.toggle-latest');
    Route::get('/products/{product}/documents/{productDocument}/preview', [ProductDocumentController::class, 'preview'])->name('products.documents.preview');
    Route::get('/products/{product}/documents/{productDocument}/download', [ProductDocumentController::class, 'download'])->name('products.documents.download');
    Route::get('/products/{product}/documents/download-all', [ProductDocumentController::class, 'downloadAllZip'])->name('products.documents.download-all');
    Route::post('/products/{product}/documents/{productDocument}/delete', [ProductDocumentController::class, 'destroy'])->name('products.documents.destroy');
    Route::delete('/products/{product}/documents/{productDocument}', [ProductDocumentController::class, 'destroy'])->name('products.documents.delete');

    // Document Sharing API
    Route::post('/products/{product}/documents/share', [ProductDocumentController::class, 'createShare'])->name('products.documents.share.create');
    Route::delete('/products/{product}/documents/share/{share}', [ProductDocumentController::class, 'deleteShare'])->name('products.documents.share.delete');

    // 7. Sales Orders & Partial Dispatches (Create, Edit, Delete, Revisions)
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/orders/{order}/revisions', [OrderController::class, 'revisions'])->name('orders.revisions');
    Route::post('/orders/{order}/update', [OrderController::class, 'update'])->name('orders.update');
    Route::post('/orders/{order}/advance', [OrderController::class, 'recordAdvance'])->name('orders.advance');
    Route::post('/orders/{order}/delete', [OrderController::class, 'destroy'])->name('orders.destroy');

    // 8. Commercial Transport & LR Records (Multi-PO, Private LR Upload/Viewer, Edit, Delete)
    Route::get('/shipments', [ShipmentController::class, 'index'])->name('shipments.index');
    Route::post('/shipments', [ShipmentController::class, 'store'])->name('shipments.store');
    Route::get('/shipments/{shipment}/lr', [ShipmentController::class, 'viewLr'])->name('shipments.lr');
    Route::post('/shipments/{shipment}/update', [ShipmentController::class, 'update'])->name('shipments.update');
    Route::post('/shipments/{shipment}/status', [ShipmentController::class, 'updateStatus'])->name('shipments.status');
    Route::post('/shipments/{shipment}/delete', [ShipmentController::class, 'destroy'])->name('shipments.destroy');

    // 9. Invoices & AR Ledger (Create, Edit, Delete with Payment Protection)
    Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::post('/invoices', [InvoiceController::class, 'store'])->name('invoices.store');
    Route::get('/invoices/{invoice}/pdf', [InvoiceController::class, 'downloadPdf'])->name('invoices.pdf');
    Route::post('/invoices/{invoice}/update', [InvoiceController::class, 'update'])->name('invoices.update');
    Route::post('/invoices/{invoice}/delete', [InvoiceController::class, 'destroy'])->name('invoices.destroy');
    Route::post('/invoices/receipt', [InvoiceController::class, 'storeReceipt'])->name('invoices.receipt');

    // Credit Notes & Debit Notes (Sales Returns, Shortages, Rate Revisions)
    Route::get('/credit-debit-notes', [CreditDebitNoteController::class, 'index'])->name('credit-debit-notes.index');
    Route::post('/credit-debit-notes', [CreditDebitNoteController::class, 'store'])->name('credit-debit-notes.store');
    Route::get('/credit-debit-notes/{creditDebitNote}', [CreditDebitNoteController::class, 'show'])->name('credit-debit-notes.show');
    Route::get('/credit-debit-notes/{creditDebitNote}/print', [CreditDebitNoteController::class, 'print'])->name('credit-debit-notes.print');
    Route::post('/credit-debit-notes/{creditDebitNote}/cancel', [CreditDebitNoteController::class, 'cancel'])->name('credit-debit-notes.cancel');
    Route::get('/api/invoices/{invoice}/details', [CreditDebitNoteController::class, 'apiGetInvoice'])->name('api.invoices.details');

    // Document File Handling (Direct View & Download from Transactions)
    Route::redirect('/documents', '/')->name('documents.index');
    Route::get('/documents/check-duplicate', [DocumentController::class, 'checkDuplicate'])->name('documents.check-duplicate');
    Route::get('/documents/{document}', [DocumentController::class, 'show'])->name('documents.show');
    Route::get('/documents/{document}/preview', [DocumentController::class, 'preview'])->name('documents.preview');
    Route::get('/documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
    Route::post('/documents/{document}/delete', [DocumentController::class, 'destroy'])->name('documents.destroy');

    // 10. Vendors & Suppliers (Raw Material & Packaging)
    Route::get('/vendors', [VendorController::class, 'index'])->name('vendors.index');
    Route::post('/vendors', [VendorController::class, 'store'])->name('vendors.store');
    Route::post('/vendors/{vendor}/update', [VendorController::class, 'update'])->name('vendors.update');
    Route::post('/vendors/{vendor}/delete', [VendorController::class, 'destroy'])->name('vendors.destroy');

    // 11. Transporters Directory, Profile & Transport Ledger
    Route::get('/transporters', [TransporterController::class, 'index'])->name('transporters.index');
    Route::post('/transporters', [TransporterController::class, 'store'])->name('transporters.store');
    Route::get('/transporters/{transporter}', [TransporterController::class, 'show'])->name('transporters.show');
    Route::post('/transporters/{transporter}/update', [TransporterController::class, 'update'])->name('transporters.update');
    Route::post('/transporters/{transporter}/delete', [TransporterController::class, 'destroy'])->name('transporters.destroy');
    Route::get('/transporters/{transporter}/ledger', [TransporterController::class, 'ledger'])->name('transporters.ledger');
    Route::get('/transporters/{transporter}/ledger/export', [TransporterController::class, 'exportLedger'])->name('transporters.ledger.export');
    Route::post('/transporters/{transporter}/payments', [TransporterController::class, 'storePayment'])->name('transporters.payments.store');

    // 12. Follow-up Tasks & Next Action Engine
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
    Route::post('/tasks/{task}/complete', [TaskController::class, 'complete'])->name('tasks.complete');

    // 13. Production & Quality Batches
    Route::get('/production', [ProductionController::class, 'index'])->name('production.index');
    Route::post('/production/batch', [ProductionController::class, 'storeBatch'])->name('production.batch.store');

    // 14. AI Natural Language Assistant
    Route::get('/assistant', [AssistantController::class, 'index'])->name('assistant.index');
    Route::post('/assistant/query', [AssistantController::class, 'query'])->name('assistant.query');

    // 15. Excel Migration & Export Hub
    Route::get('/excel', [ExcelController::class, 'index'])->name('excel.index');
    Route::get('/excel/export', [ExcelController::class, 'export'])->name('excel.export');

    // 16. Organization Logo (Any Authenticated Tenant Member)
    Route::get('/tenants/{tenant}/logo', [TenantController::class, 'logo'])->name('tenants.logo');

    // 17. Organization & Team Settings (Strictly Admin/Owner/MD Isolated)
    Route::middleware('role:OWNER,ADMIN,MANAGING_DIRECTOR')->group(function () {
        Route::get('/organization/settings', [TenantController::class, 'settings'])->name('organization.settings');
        Route::post('/organization/settings', [TenantController::class, 'updateSettings'])->name('organization.settings.update');
        Route::get('/organization/team', [TenantController::class, 'team'])->name('organization.team');
        Route::post('/organization/team/invite', [TenantController::class, 'inviteMember'])->name('organization.team.invite');
        Route::post('/organization/team/{user}/remove', [TenantController::class, 'removeMember'])->name('organization.team.remove');
    });

    // 18. Global Search API
    Route::get('/search', [SearchController::class, 'search'])->name('search');
});

// Public Document Sharing Portal (No Authentication Required, Optional PIN)
Route::get('/shared/products/{shareToken}', [ProductDocumentController::class, 'viewShared'])->name('products.documents.shared');
Route::post('/shared/products/{shareToken}/verify', [ProductDocumentController::class, 'verifySharePassword'])->middleware('throttle:10,1')->name('products.documents.shared.verify');
Route::get('/shared/products/{shareToken}/download/{productDocument}', [ProductDocumentController::class, 'downloadSharedDocument'])->name('products.documents.shared.download');
Route::get('/shared/products/{shareToken}/preview/{productDocument}', [ProductDocumentController::class, 'previewSharedDocument'])->name('products.documents.shared.preview');
Route::get('/shared/products/{shareToken}/download-all', [ProductDocumentController::class, 'downloadSharedZip'])->name('products.documents.shared.download-all');
