<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\DocumentVersion;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\DocumentParserService;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DocumentController extends Controller
{
    protected DocumentParserService $parser;

    public function __construct(DocumentParserService $parser)
    {
        $this->parser = $parser;
    }

    /**
     * Document Centre page is removed. Redirect to Dashboard.
     */
    public function index(Request $request)
    {
        return redirect()->route('dashboard');
    }

    /**
     * AJAX Parse Endpoint: Extracts data from dropped file for user review screen.
     */
    public function parse(Request $request)
    {
        Gate::authorize('create', BusinessDocument::class);

        $request->validate([
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,webp,xlsx,xls,csv|max:20480',
            'document_type' => 'nullable|string|in:PO,INVOICE,LR',
        ]);

        $tenantId = TenantManager::getTenantId();
        $parsed = $this->parser->parse(
            $request->file('file'),
            $request->input('document_type'),
            $tenantId
        );

        return response()->json([
            'success' => true,
            'data' => $parsed,
        ]);
    }

    /**
     * Store finalized document after user verification on the Extracted Details screen.
     */
    public function store(Request $request)
    {
        Gate::authorize('create', BusinessDocument::class);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'document_type' => 'required|string|in:PO,INVOICE,LR,OTHER,CLIENT_DOC',
            'document_number' => 'required|string|max:100',
            'title' => 'nullable|string|max:255',
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'document_date' => 'required|date',
            'due_date' => 'nullable|date',
            'total_amount' => 'required|numeric|min:0',
            'taxable_amount' => 'nullable|numeric|min:0',
            'tax_amount' => 'nullable|numeric|min:0',
            'payment_terms' => 'nullable|string|max:150',
            'delivery_location' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'status' => 'nullable|string|max:40',
            'sales_order_id' => ['nullable', Rule::exists('sales_orders', 'id')->where('tenant_id', $tenantId)],
            'commercial_shipment_id' => ['nullable', Rule::exists('commercial_shipments', 'id')->where('tenant_id', $tenantId)],
            'invoice_id' => ['nullable', Rule::exists('invoices', 'id')->where('tenant_id', $tenantId)],
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,webp,xlsx,xls,csv|max:25600',
            'items' => 'nullable|array',
            'items.*.product_id' => ['nullable', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'items.*.quantity' => 'nullable|numeric|min:0.01',
            'items.*.rate' => 'nullable|numeric|min:0.01',
        ]);

        DB::beginTransaction();
        try {
            $file = $request->file('file');
            $originalName = sanitizeDownloadFilename($file->getClientOriginalName(), 'document');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
            $safeDocNum = Str::slug($validated['document_number'], '_');
            $storageFilename = "doc_{$tenantId}_{$validated['document_type']}_{$safeDocNum}_".time().'.'.$ext;

            // Store file securely on private storage disk
            $disk = appStorageDisk();
            $storedPath = $file->storeAs("documents/{$tenantId}", $storageFilename, $disk);

            // 1. Create BusinessDocument Master Record
            $document = BusinessDocument::create([
                'tenant_id' => $tenantId,
                'document_type' => $validated['document_type'],
                'title' => $validated['title'] ?? null,
                'document_number' => strtoupper(trim($validated['document_number'])),
                'document_date' => Carbon::parse($validated['document_date']),
                'due_date' => ! empty($validated['due_date']) ? Carbon::parse($validated['due_date']) : null,
                'customer_id' => $validated['customer_id'],
                'sales_order_id' => $validated['sales_order_id'] ?? null,
                'commercial_shipment_id' => $validated['commercial_shipment_id'] ?? null,
                'invoice_id' => $validated['invoice_id'] ?? null,
                'total_amount' => (float) $validated['total_amount'],
                'taxable_amount' => (float) ($validated['taxable_amount'] ?? $validated['total_amount']),
                'tax_amount' => (float) ($validated['tax_amount'] ?? 0),
                'currency' => 'INR',
                'payment_terms' => $validated['payment_terms'] ?? '30 Days Credit',
                'delivery_location' => $validated['delivery_location'] ?? null,
                'status' => $validated['status'] ?? 'VERIFIED',
                'notes' => $validated['notes'] ?? null,
                'extracted_metadata' => [
                    'verified_items' => $request->input('items', []),
                    'uploader_ip' => $request->ip(),
                ],
                'current_version' => 1,
                'created_by_user_id' => auth()->id(),
            ]);

            // 2. Create Initial Document Version (v1)
            DocumentVersion::create([
                'tenant_id' => $tenantId,
                'document_id' => $document->id,
                'version_number' => 1,
                'file_path' => $storedPath,
                'file_name' => $originalName,
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'uploaded_by_user_id' => auth()->id(),
                'change_note' => 'Initial upload and verification',
                'is_active' => true,
            ]);

            // 3. Smart Link (No Creation)
            if ($validated['document_type'] === 'PO' && ! empty($validated['sales_order_id'])) {
                $so = SalesOrder::where('tenant_id', $tenantId)->find($validated['sales_order_id']);
                if ($so && empty($so->po_number)) {
                    $so->update([
                        'po_number' => $document->document_number,
                        'po_date' => $document->document_date,
                    ]);
                }
            }

            if ($validated['document_type'] === 'INVOICE' && empty($validated['invoice_id'])) {
                $existingInv = Invoice::where('tenant_id', $tenantId)
                    ->where('invoice_number', $document->document_number)
                    ->first();

                if ($existingInv) {
                    $document->update(['invoice_id' => $existingInv->id]);
                }
            }

            if ($validated['document_type'] === 'LR' && ! empty($validated['commercial_shipment_id'])) {
                $shipment = CommercialShipment::where('tenant_id', $tenantId)->find($validated['commercial_shipment_id']);
                if ($shipment && empty($shipment->proof_document_url)) {
                    $shipment->update(['proof_document_url' => $storedPath]);
                }
            }

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'document' => $document->load(['customer', 'activeVersion']),
                    'message' => "✓ {$document->type_label} #{$document->document_number} saved successfully!",
                ]);
            }

            return back()->with('success', "✓ {$document->type_label} #{$document->document_number} uploaded and saved successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to save document: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->except(['file']),
            ]);

            $errMsg = config('app.debug')
                ? 'Failed to save document: '.$e->getMessage()
                : 'Failed to save document. Please try again.';

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $errMsg,
                ], 500);
            }

            return back()->with('error', $errMsg)->withInput();
        }
    }

    /**
     * Show document metadata, versions, and full relationship chain in JSON (for preview modal).
     */
    public function show(BusinessDocument $document)
    {
        Gate::authorize('view', $document);

        $document->load(['customer', 'salesOrder', 'shipment', 'invoice', 'activeVersion', 'versions.uploadedByUser', 'createdByUser']);

        return response()->json([
            'success' => true,
            'document' => [
                'id' => $document->public_id ?? $document->id,
                'document_type' => $document->document_type,
                'type_label' => $document->type_label,
                'type_badge_color' => $document->type_badge_color,
                'document_number' => $document->document_number,
                'document_date' => $document->document_date?->format('d M Y'),
                'due_date' => $document->due_date?->format('d M Y'),
                'status' => $document->status,
                'total_amount' => (float) $document->total_amount,
                'taxable_amount' => (float) $document->taxable_amount,
                'tax_amount' => (float) $document->tax_amount,
                'payment_terms' => $document->payment_terms,
                'delivery_location' => $document->delivery_location,
                'notes' => $document->notes,
                'current_version' => $document->current_version,
                'preview_url' => route('documents.preview', $document),
                'download_url' => route('documents.download', $document),
                'active_file_name' => $document->activeVersion?->file_name ?? 'Document',
                'active_file_size' => $document->activeVersion?->formatted_file_size ?? '0 B',
                'is_pdf' => $document->activeVersion?->is_pdf ?? false,
                'is_image' => $document->activeVersion?->is_image ?? false,
                'is_excel' => $document->activeVersion?->is_excel ?? false,
                'connected_chain' => $document->connected_chain,
                'versions' => $document->versions->map(fn ($v) => [
                    'version_number' => $v->version_number,
                    'file_name' => $v->file_name,
                    'file_size' => $v->formatted_file_size,
                    'change_note' => $v->change_note,
                    'is_active' => $v->is_active,
                    'uploaded_by' => $v->uploadedByUser?->name ?? 'System',
                    'uploaded_at' => $v->created_at?->format('d M Y, h:i A'),
                    'preview_url' => route('documents.preview', ['document' => $document, 'v' => $v->version_number]),
                ]),
            ],
        ]);
    }

    /**
     * Preview Document File: Authenticated streaming with proper MIME and security headers.
     */
    public function preview(Request $request, BusinessDocument $document)
    {
        Gate::authorize('view', $document);

        $version = $this->resolveRequestedVersion($request, $document);
        $safePath = normalizeSafeStoragePath($version->file_path);
        if ($safePath === null) {
            abort(404, 'Document file path is invalid.');
        }

        $disk = resolveStorageDiskForFile($safePath);
        if (! Storage::disk($disk)->exists($safePath)) {
            abort(404, 'Document file not found in storage.');
        }

        $mime = $version->mime_type ?: Storage::disk($disk)->mimeType($safePath) ?: 'application/octet-stream';
        // Prevent active content sniffing/rendering for HTML/SVG if ever uploaded
        if (in_array(strtolower((string) $mime), ['text/html', 'application/xhtml+xml', 'image/svg+xml'], true)) {
            $mime = 'application/octet-stream';
        }

        $stream = Storage::disk($disk)->readStream($safePath);
        if ($stream === false) {
            abort(404, 'Unable to read document stream.');
        }

        $safeFileName = sanitizeDownloadFilename($version->file_name, 'document');

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$safeFileName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    /**
     * Download Document File.
     */
    public function download(Request $request, BusinessDocument $document)
    {
        Gate::authorize('view', $document);

        $version = $this->resolveRequestedVersion($request, $document);
        $safePath = normalizeSafeStoragePath($version->file_path);
        if ($safePath === null) {
            abort(404, 'Document file path is invalid.');
        }

        $disk = resolveStorageDiskForFile($safePath);
        if (! Storage::disk($disk)->exists($safePath)) {
            abort(404, 'Document file not found in storage.');
        }

        $safeFileName = sanitizeDownloadFilename($version->file_name, 'document');

        return Storage::disk($disk)->download($safePath, $safeFileName, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    /**
     * Upload a new revision/version for an existing document.
     */
    public function newVersion(Request $request, BusinessDocument $document)
    {
        Gate::authorize('update', $document);

        $tenantId = TenantManager::getTenantId();

        $request->validate([
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,webp,xlsx,xls,csv|max:25600',
            'change_note' => 'nullable|string|max:255',
        ]);

        $file = $request->file('file');
        $originalName = sanitizeDownloadFilename($file->getClientOriginalName(), 'document');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $nextVersion = $document->current_version + 1;
        $safeDocNum = Str::slug($document->document_number, '_');
        $storageFilename = "doc_{$tenantId}_{$document->document_type}_{$safeDocNum}_v{$nextVersion}_".time().'.'.$ext;

        $disk = appStorageDisk();
        $storedPath = $file->storeAs("documents/{$tenantId}", $storageFilename, $disk);

        try {
            DB::transaction(function () use ($document, $tenantId, $file, $originalName, $storedPath, $nextVersion, $request) {
                $document->versions()->update(['is_active' => false]);

                DocumentVersion::create([
                    'tenant_id' => $tenantId,
                    'document_id' => $document->id,
                    'version_number' => $nextVersion,
                    'file_path' => $storedPath,
                    'file_name' => $originalName,
                    'file_size' => $file->getSize(),
                    'mime_type' => $file->getMimeType(),
                    'uploaded_by_user_id' => auth()->id(),
                    'change_note' => $request->input('change_note') ?: "Version {$nextVersion} uploaded",
                    'is_active' => true,
                ]);

                $document->update(['current_version' => $nextVersion]);
            });

            return back()->with('success', "✓ Version {$nextVersion} of {$document->type_label} #{$document->document_number} uploaded successfully!");
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($storedPath);
            Log::error("Failed to upload new version for document #{$document->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            $errMsg = config('app.debug')
                ? 'Failed to upload new version: '.$e->getMessage()
                : 'Failed to upload new version. Please try again.';

            return back()->with('error', $errMsg);
        }
    }

    /**
     * Delete a document and its stored files.
     */
    public function destroy(BusinessDocument $document)
    {
        Gate::authorize('delete', $document);

        $num = $document->document_number;

        try {
            DB::transaction(function () use ($document) {
                foreach ($document->versions as $v) {
                    $safePath = normalizeSafeStoragePath($v->file_path);
                    if ($safePath !== null) {
                        $disk = resolveStorageDiskForFile($safePath);
                        if (Storage::disk($disk)->exists($safePath)) {
                            Storage::disk($disk)->delete($safePath);
                        }
                    }
                }
                $document->delete();
            });

            return back()->with('success', "✓ Document #{$num} removed successfully.");
        } catch (\Throwable $e) {
            Log::error("Failed to delete document #{$document->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            $errMsg = config('app.debug')
                ? 'Failed to delete document: '.$e->getMessage()
                : 'Failed to delete document. Please try again.';

            return back()->with('error', $errMsg);
        }
    }

    /**
     * Real-time duplicate check API.
     */
    public function checkDuplicate(Request $request)
    {
        Gate::authorize('viewAny', BusinessDocument::class);

        $tenantId = TenantManager::getTenantId();
        $type = $request->query('type', $request->query('document_type', 'PO'));
        $number = trim((string) $request->query('number', $request->query('document_number', '')));
        $customerId = $request->query('customer_id') ? (int) $request->query('customer_id') : null;

        $dup = $this->parser->checkDuplicate($type, $number, $customerId, $tenantId);

        return response()->json([
            'is_duplicate' => ! empty($dup),
            'duplicate' => $dup,
            'document_number' => $number,
        ]);
    }

    protected function resolveRequestedVersion(Request $request, BusinessDocument $document): DocumentVersion
    {
        $requestedVersion = $request->query('v');
        if ($requestedVersion !== null && $requestedVersion !== '') {
            return $document->versions()->where('version_number', (int) $requestedVersion)->firstOrFail();
        }

        return $document->activeVersion ?: $document->versions()->firstOrFail();
    }
}
