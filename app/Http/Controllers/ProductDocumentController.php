<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductDocumentShare;
use App\Scopes\TenantScope;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use ZipArchive;

class ProductDocumentController extends Controller
{
    private function getStorageDisk(?string $path = null): string
    {
        return $path ? resolveStorageDiskForFile($path) : appStorageDisk();
    }

    /**
     * Resolve safe storage disk + path or abort 404.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveValidatedFile(ProductDocument $doc): array
    {
        $safePath = normalizeSafeStoragePath($doc->file_path);
        if ($safePath === null) {
            abort(404, 'File path is invalid.');
        }

        $disk = resolveStorageDiskForFile($safePath);
        if (! Storage::disk($disk)->exists($safePath)) {
            abort(404, 'File not found on storage.');
        }

        return [$disk, $safePath];
    }

    /**
     * Stream a document inline with hardened MIME and nosniff headers.
     */
    private function streamInlineResponse(ProductDocument $doc)
    {
        [$disk, $safePath] = $this->resolveValidatedFile($doc);

        $mimeType = $doc->mime_type ?: Storage::disk($disk)->mimeType($safePath) ?: 'application/octet-stream';
        if (in_array(strtolower((string) $mimeType), ['text/html', 'application/xhtml+xml', 'image/svg+xml'], true)) {
            $mimeType = 'application/octet-stream';
        }

        $stream = Storage::disk($disk)->readStream($safePath);
        if ($stream === false) {
            abort(404, 'Unable to read file stream.');
        }

        $safeFileName = sanitizeDownloadFilename($doc->file_name, 'document');

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="'.$safeFileName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * Download a document as an attachment with sanitized filename and nosniff header.
     */
    private function downloadAttachmentResponse(ProductDocument $doc)
    {
        [$disk, $safePath] = $this->resolveValidatedFile($doc);
        $safeFileName = sanitizeDownloadFilename($doc->file_name, 'document');

        return Storage::disk($disk)->download($safePath, $safeFileName, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Get JSON list of all documents and photos for a product
     */
    public function getDocuments(Product $product)
    {
        Gate::authorize('view', $product);

        $product->load(['category', 'documents.createdByUser', 'shares']);

        $photos = $product->documents
            ->where('document_type', ProductDocument::TYPE_PHOTO)
            ->sortBy('sort_order')
            ->values()
            ->map(function ($p) use ($product) {
                return array_merge($p->toArray(), [
                    'preview_url' => route('products.documents.preview', [$product, $p]),
                    'download_url' => route('products.documents.download', [$product, $p]),
                ]);
            });

        $documents = $product->documents
            ->where('document_type', '!=', ProductDocument::TYPE_PHOTO)
            ->sortBy(fn ($d) => [$d->document_type, ! $d->is_latest, -$d->id])
            ->values()
            ->map(function ($d) use ($product) {
                return array_merge($d->toArray(), [
                    'preview_url' => route('products.documents.preview', [$product, $d]),
                    'download_url' => route('products.documents.download', [$product, $d]),
                    'is_expired' => $d->is_expired,
                    'days_until_expiry' => $d->days_until_expiry,
                    'type_label' => $d->type_label,
                    'type_icon' => $d->type_icon,
                    'type_badge_class' => $d->type_badge_class,
                    'formatted_file_size' => $d->formatted_file_size,
                    'created_at_human' => $d->created_at ? $d->created_at->format('d M Y') : '',
                ]);
            });

        return response()->json([
            'success' => true,
            'product' => [
                'id' => $product->id,
                'public_id' => $product->public_id,
                'product_code' => $product->product_code,
                'product_name' => $product->product_name,
                'hsn_code' => $product->hsn_code,
                'category_name' => $product->category?->name ?? 'Product',
                'summary' => $product->document_badge_summary,
            ],
            'photos' => $photos,
            'documents' => $documents,
            'shares' => $product->shares->map(fn ($s) => [
                'id' => $s->id,
                'title' => $s->title,
                'share_url' => route('products.documents.shared', $s->share_token),
                'share_token' => $s->share_token,
                'has_password' => $s->has_password,
                'is_expired' => $s->is_expired,
                'expires_at_formatted' => $s->expires_at ? $s->expires_at->format('d M Y H:i') : 'Never',
                'views_count' => $s->views_count,
                'selected_document_ids' => $s->selected_document_ids,
                'created_at_formatted' => $s->created_at->format('d M Y'),
            ]),
        ]);
    }

    /**
     * Upload one or multiple product photos
     */
    public function uploadPhotos(Request $request, Product $product)
    {
        Gate::authorize('manageDocuments', $product);

        $request->validate([
            'photos' => 'required',
            'photos.*' => 'file|mimes:jpeg,jpg,png,webp,gif|max:20480', // max 20MB per photo
        ]);

        $files = $request->file('photos');
        if (! is_array($files)) {
            $files = [$files];
        }

        $existingPhotosCount = ProductDocument::where('product_id', $product->id)
            ->where('document_type', ProductDocument::TYPE_PHOTO)
            ->count();

        $disk = appStorageDisk();
        $uploaded = [];

        DB::beginTransaction();
        try {
            foreach ($files as $index => $file) {
                if (! $file || ! $file->isValid()) {
                    continue;
                }

                $originalName = sanitizeDownloadFilename($file->getClientOriginalName(), 'photo');
                $extension = strtolower($file->getClientOriginalExtension() ?: 'jpg');
                $mimeType = $file->getMimeType();
                $fileSize = $file->getSize();

                $storedName = Str::random(32).'.'.$extension;
                $folder = "product-media/{$product->tenant_id}/{$product->id}/photos";
                $filePath = $file->storeAs($folder, $storedName, $disk);

                $isPrimary = ($existingPhotosCount === 0 && $index === 0);
                $sortOrder = $existingPhotosCount + $index;

                $doc = ProductDocument::create([
                    'tenant_id' => $product->tenant_id,
                    'product_id' => $product->id,
                    'document_type' => ProductDocument::TYPE_PHOTO,
                    'title' => pathinfo($originalName, PATHINFO_FILENAME),
                    'file_path' => $filePath,
                    'file_name' => $originalName,
                    'file_size' => $fileSize,
                    'mime_type' => $mimeType,
                    'is_latest' => true,
                    'is_primary' => $isPrimary,
                    'sort_order' => $sortOrder,
                    'created_by_user_id' => auth()->id(),
                ]);

                $uploaded[] = $doc;
            }

            DB::commit();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => count($uploaded).' photo(s) uploaded successfully.',
                    'photos' => $uploaded,
                ]);
            }

            return back()->with('success', count($uploaded).' photo(s) uploaded successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to upload product photos: '.$e->getMessage(), [
                'product_id' => $product->id,
                'exception' => $e,
            ]);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to upload photos: '.$e->getMessage(),
                ], 422);
            }

            return back()->with('error', 'Failed to upload photos: '.$e->getMessage());
        }
    }

    /**
     * Upload a Product Document (COA, Spec Sheet, MSDS, Other)
     */
    public function uploadDocument(Request $request, Product $product)
    {
        Gate::authorize('manageDocuments', $product);

        // Normalize aliases before validation
        if ($request->has('document_type')) {
            $type = strtoupper(trim((string) $request->input('document_type')));
            if ($type === 'SPECIFICATION_SHEET') {
                $type = ProductDocument::TYPE_SPECIFICATION;
            }
            $request->merge(['document_type' => $type]);
        }

        $request->validate([
            'document_type' => 'required|string|in:PHOTO,COA,SPECIFICATION,MSDS,OTHER',
            'file' => 'required_without:document|nullable|file|mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png,webp,txt|max:51200', // max 50MB
            'document' => 'required_without:file|nullable|file|mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png,webp,txt|max:51200', // max 50MB
            'title' => 'nullable|string|max:255',
            'file_name' => 'nullable|string|max:255',
            'version' => 'nullable|string|max:50',
            'valid_until' => 'nullable|date',
            'is_latest' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        $file = $request->file('file') ?: $request->file('document');
        $originalName = sanitizeDownloadFilename($file->getClientOriginalName(), 'document');
        $extension = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $mimeType = $file->getMimeType();
        $fileSize = $file->getSize();

        $disk = appStorageDisk();
        $type = strtoupper((string) $request->input('document_type'));
        $requestedFileName = $request->input('file_name')
            ? sanitizeDownloadFilename($request->input('file_name'), $originalName)
            : $originalName;
        $title = $request->input('title') ?: ($request->input('file_name') ?: pathinfo($originalName, PATHINFO_FILENAME));
        $fileName = $requestedFileName;
        if (! str_contains($fileName, '.') && $extension !== '') {
            $fileName .= '.'.$extension;
        }

        $version = $request->input('version') ?: null;
        $validUntil = $request->input('valid_until') ?: null;
        $isLatest = $request->boolean('is_latest', true);
        $notes = $request->input('notes') ?: null;

        $storedName = Str::random(32).'.'.$extension;
        $folder = "product-media/{$product->tenant_id}/{$product->id}/docs";
        $filePath = $file->storeAs($folder, $storedName, $disk);

        DB::beginTransaction();
        try {
            if ($isLatest) {
                ProductDocument::where('product_id', $product->id)
                    ->where('document_type', $type)
                    ->update(['is_latest' => false]);
            }

            $doc = ProductDocument::create([
                'tenant_id' => $product->tenant_id,
                'product_id' => $product->id,
                'document_type' => $type,
                'title' => $title,
                'file_path' => $filePath,
                'file_name' => $fileName,
                'file_size' => $fileSize,
                'mime_type' => $mimeType,
                'version' => $version,
                'valid_until' => $validUntil,
                'is_latest' => $isLatest,
                'is_primary' => false,
                'sort_order' => 0,
                'notes' => $notes,
                'created_by_user_id' => auth()->id(),
            ]);

            DB::commit();

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => "Document '{$originalName}' uploaded successfully.",
                    'document' => $doc,
                ]);
            }

            return back()->with('success', "✓ Document '{$originalName}' uploaded successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to upload document: '.$e->getMessage(), [
                'product_id' => $product->id,
                'exception' => $e,
            ]);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to upload document: '.$e->getMessage(),
                ], 422);
            }

            return back()->with('error', 'Failed to upload document: '.$e->getMessage());
        }
    }

    /**
     * Set a photo as the primary product image
     */
    public function setPrimaryPhoto(Product $product, ProductDocument $productDocument)
    {
        Gate::authorize('manageDocuments', $product);

        if ((int) $productDocument->product_id !== (int) $product->id) {
            abort(404);
        }

        if ($productDocument->document_type !== ProductDocument::TYPE_PHOTO) {
            return response()->json(['success' => false, 'message' => 'Document is not a photo.'], 422);
        }

        DB::beginTransaction();
        try {
            ProductDocument::where('product_id', $product->id)
                ->where('document_type', ProductDocument::TYPE_PHOTO)
                ->update(['is_primary' => false]);

            $productDocument->update(['is_primary' => true]);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Primary photo updated.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Reorder photos
     */
    public function reorderPhotos(Request $request, Product $product)
    {
        Gate::authorize('manageDocuments', $product);

        $validated = $request->validate([
            'photo_ids' => ['required', 'array', 'min:1'],
            'photo_ids.*' => [
                'required',
                'integer',
                Rule::exists('product_documents', 'id')
                    ->where('tenant_id', $product->tenant_id)
                    ->where('product_id', $product->id)
                    ->where('document_type', ProductDocument::TYPE_PHOTO),
            ],
        ]);

        DB::beginTransaction();
        try {
            foreach ($validated['photo_ids'] as $order => $id) {
                ProductDocument::where('product_id', $product->id)
                    ->where('document_type', ProductDocument::TYPE_PHOTO)
                    ->where('id', $id)
                    ->update(['sort_order' => (int) $order]);
            }
            DB::commit();

            return response()->json(['success' => true, 'message' => 'Photos reordered successfully.']);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Toggle document latest version flag
     */
    public function toggleLatest(Product $product, ProductDocument $productDocument)
    {
        Gate::authorize('manageDocuments', $product);

        if ((int) $productDocument->product_id !== (int) $product->id) {
            abort(404);
        }

        $newVal = ! $productDocument->is_latest;

        DB::beginTransaction();
        try {
            if ($newVal) {
                ProductDocument::where('product_id', $product->id)
                    ->where('document_type', $productDocument->document_type)
                    ->where('id', '!=', $productDocument->id)
                    ->update(['is_latest' => false]);
            }

            $productDocument->update(['is_latest' => $newVal]);
            DB::commit();

            return response()->json([
                'success' => true,
                'is_latest' => $productDocument->is_latest,
                'message' => $productDocument->is_latest ? 'Marked as latest version.' : 'Unmarked from latest.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Preview document inline in browser
     */
    public function preview(Product $product, ProductDocument $productDocument)
    {
        Gate::authorize('view', $product);

        if ((int) $productDocument->product_id !== (int) $product->id) {
            abort(404);
        }

        return $this->streamInlineResponse($productDocument);
    }

    /**
     * Download document as attachment
     */
    public function download(Product $product, ProductDocument $productDocument)
    {
        Gate::authorize('view', $product);

        if ((int) $productDocument->product_id !== (int) $product->id) {
            abort(404);
        }

        return $this->downloadAttachmentResponse($productDocument);
    }

    /**
     * Download all documents and photos of a product as a ZIP
     */
    public function downloadAllZip(Product $product)
    {
        Gate::authorize('view', $product);

        $product->load('documents');
        $docs = $product->documents;

        if ($docs->isEmpty()) {
            return back()->with('error', 'No documents available to download.');
        }

        $zipFileName = sanitizeDownloadFilename(Str::slug($product->product_code ?: $product->product_name).'_Documents_'.date('Ymd').'.zip', 'documents.zip');
        $tempZipPath = tempnam(sys_get_temp_dir(), 'zip_');

        $zip = new ZipArchive;
        if ($zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            abort(500, 'Could not create ZIP file.');
        }

        $addedNames = [];
        foreach ($docs as $doc) {
            $safePath = normalizeSafeStoragePath($doc->file_path);
            if ($safePath === null) {
                continue;
            }
            $docDisk = $this->getStorageDisk($safePath);
            if (Storage::disk($docDisk)->exists($safePath)) {
                $content = Storage::disk($docDisk)->get($safePath);

                $folder = match ($doc->document_type) {
                    ProductDocument::TYPE_PHOTO => 'Photos',
                    ProductDocument::TYPE_COA => 'COA',
                    ProductDocument::TYPE_SPECIFICATION => 'Specifications',
                    ProductDocument::TYPE_MSDS => 'MSDS',
                    default => 'Other_Documents',
                };

                $filename = sanitizeDownloadFilename($doc->file_name, 'document');
                $zipEntryName = "{$folder}/{$filename}";

                $counter = 1;
                while (in_array($zipEntryName, $addedNames, true)) {
                    $pi = pathinfo($filename);
                    $nameOnly = $pi['filename'];
                    $ext = ! empty($pi['extension']) ? '.'.$pi['extension'] : '';
                    $zipEntryName = "{$folder}/{$nameOnly}_{$counter}{$ext}";
                    $counter++;
                }

                $addedNames[] = $zipEntryName;
                $zip->addFromString($zipEntryName, $content);
            }
        }

        $zip->close();

        return response()->download($tempZipPath, $zipFileName, [
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Delete document or photo
     */
    public function destroy(Product $product, ProductDocument $productDocument)
    {
        Gate::authorize('manageDocuments', $product);

        if ((int) $productDocument->product_id !== (int) $product->id) {
            abort(404);
        }

        $safePath = normalizeSafeStoragePath($productDocument->file_path);
        $disk = $safePath !== null ? $this->getStorageDisk($safePath) : appStorageDisk();
        $wasPrimary = $productDocument->is_primary;
        $isPhoto = $productDocument->document_type === ProductDocument::TYPE_PHOTO;

        DB::beginTransaction();
        try {
            if ($safePath !== null && Storage::disk($disk)->exists($safePath)) {
                Storage::disk($disk)->delete($safePath);
            }

            $productDocument->delete();

            if ($wasPrimary && $isPhoto) {
                $nextPhoto = ProductDocument::where('product_id', $product->id)
                    ->where('document_type', ProductDocument::TYPE_PHOTO)
                    ->orderBy('sort_order')
                    ->first();
                if ($nextPhoto) {
                    $nextPhoto->update(['is_primary' => true]);
                }
            }

            DB::commit();

            if (request()->wantsJson() || request()->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Document deleted successfully.',
                ]);
            }

            return back()->with('success', 'Document deleted successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to delete product document: '.$e->getMessage());

            if (request()->wantsJson() || request()->ajax()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
            }

            return back()->with('error', 'Failed to delete document: '.$e->getMessage());
        }
    }

    /**
     * Create a public, time-limited share link for selected documents/photos
     */
    public function createShare(Request $request, Product $product)
    {
        Gate::authorize('manageDocuments', $product);

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'recipient_email' => 'nullable|email|max:255',
            'selected_document_ids' => 'nullable|array',
            'selected_document_ids.*' => [
                'integer',
                Rule::exists('product_documents', 'id')
                    ->where('tenant_id', $product->tenant_id)
                    ->where('product_id', $product->id),
            ],
            'expires_in' => 'required|string|in:24h,7d,30d,90d,never',
            'password' => 'nullable|string|min:4|max:50',
        ]);

        $expiresAt = match ($validated['expires_in']) {
            '24h' => Carbon::now()->addDay(),
            '7d' => Carbon::now()->addDays(7),
            '30d' => Carbon::now()->addDays(30),
            '90d' => Carbon::now()->addDays(90),
            default => null,
        };

        $passwordHash = null;
        if (! empty($validated['password'])) {
            $passwordHash = Hash::make($validated['password']);
        }

        $selectedIds = $validated['selected_document_ids'] ?? null;
        if (empty($selectedIds)) {
            $selectedIds = ProductDocument::where('product_id', $product->id)->pluck('id')->toArray();
        } else {
            $selectedIds = array_values(array_map('intval', $selectedIds));
        }

        $token = Str::random(40);

        $share = ProductDocumentShare::create([
            'tenant_id' => $product->tenant_id,
            'product_id' => $product->id,
            'share_token' => $token,
            'title' => $validated['title'] ?: "Product Documentation - {$product->product_code}",
            'recipient_email' => $validated['recipient_email'] ?? null,
            'selected_document_ids' => $selectedIds,
            'password_hash' => $passwordHash,
            'expires_at' => $expiresAt,
            'created_by_user_id' => auth()->id(),
        ]);

        $shareUrl = route('products.documents.shared', ['shareToken' => $token]);

        return response()->json([
            'success' => true,
            'message' => 'Secure share link generated successfully.',
            'share_url' => $shareUrl,
            'share_token' => $token,
            'expires_at' => $expiresAt ? $expiresAt->format('d M Y, h:i A') : 'Never',
            'has_password' => ! empty($passwordHash),
            'share' => [
                'id' => $share->id,
                'title' => $share->title,
                'share_url' => $shareUrl,
                'share_token' => $share->share_token,
                'has_password' => $share->has_password,
                'is_expired' => $share->is_expired,
                'expires_at' => $share->expires_at?->toIso8601String(),
                'views_count' => $share->views_count,
            ],
        ]);
    }

    /**
     * Revoke / delete a share link
     */
    public function deleteShare(Product $product, ProductDocumentShare $share)
    {
        Gate::authorize('manageDocuments', $product);

        if ((int) $share->product_id !== (int) $product->id) {
            abort(404);
        }

        $share->delete();

        return response()->json([
            'success' => true,
            'message' => 'Share link revoked successfully.',
        ]);
    }

    // =========================================================================
    // PUBLIC CUSTOMER SHARE PORTAL (No login required)
    // =========================================================================

    /**
     * View shared product documentation portal
     */
    public function viewShared(Request $request, string $shareToken)
    {
        $share = ProductDocumentShare::withoutGlobalScope(TenantScope::class)
            ->where('share_token', $shareToken)
            ->firstOrFail();

        return TenantManager::runAsTenant($share->tenant_id, function () use ($request, $share) {
            $share->load(['product.category', 'product.documents']);

            if ($share->is_expired) {
                return view('products.share_expired', compact('share'));
            }

            if ($share->has_password) {
                $sessionKey = "doc_share_verified_{$share->id}";
                if (! $request->session()->get($sessionKey)) {
                    return view('products.share_password', compact('share'));
                }
            }

            $share->increment('views_count');
            $share->update(['last_accessed_at' => Carbon::now()]);

            $allDocs = $share->getDocuments();
            $photos = $allDocs->where('document_type', ProductDocument::TYPE_PHOTO)->sortBy('sort_order')->values();
            $documents = $allDocs->where('document_type', '!=', ProductDocument::TYPE_PHOTO)
                ->sortBy(fn ($d) => [$d->document_type, ! $d->is_latest, -$d->id])
                ->values();

            $product = $share->product;

            return view('products.share', compact('share', 'product', 'photos', 'documents'));
        });
    }

    /**
     * Verify password for protected share
     */
    public function verifySharePassword(Request $request, string $shareToken)
    {
        $share = ProductDocumentShare::withoutGlobalScope(TenantScope::class)
            ->where('share_token', $shareToken)
            ->firstOrFail();

        if ($share->is_expired) {
            return redirect()->route('products.documents.shared', $shareToken);
        }

        $request->validate([
            'password' => 'required|string|max:100',
        ]);

        if ($share->verifyPassword($request->input('password'))) {
            $sessionKey = "doc_share_verified_{$share->id}";
            $request->session()->put($sessionKey, true);

            return redirect()->route('products.documents.shared', $shareToken);
        }

        return back()->with('error', 'Invalid credentials. Please check and try again.');
    }

    /**
     * Resolve and authorize a shared document inside the share's tenant context.
     */
    private function resolveAuthorizedSharedDocument(ProductDocumentShare $share, string $productDocumentPublicId): ProductDocument
    {
        if ($share->is_expired) {
            abort(410, 'This share link has expired.');
        }

        if ($share->has_password && ! request()->session()->get("doc_share_verified_{$share->id}")) {
            abort(403, 'Authentication required.');
        }

        if (! preg_match('/^[a-f0-9]{32}$/', $productDocumentPublicId)) {
            abort(404);
        }

        $doc = ProductDocument::where('product_id', $share->product_id)
            ->where('public_id', $productDocumentPublicId)
            ->firstOrFail();

        if (! empty($share->selected_document_ids) && is_array($share->selected_document_ids)) {
            $allowedIds = array_map('intval', $share->selected_document_ids);
            if (! in_array((int) $doc->id, $allowedIds, true)) {
                abort(403, 'Document not included in this share.');
            }
        }

        return $doc;
    }

    /**
     * Public download of single document from share
     */
    public function downloadSharedDocument(string $shareToken, string $productDocument)
    {
        $share = ProductDocumentShare::withoutGlobalScope(TenantScope::class)
            ->where('share_token', $shareToken)
            ->firstOrFail();

        return TenantManager::runAsTenant($share->tenant_id, function () use ($share, $productDocument) {
            $doc = $this->resolveAuthorizedSharedDocument($share, $productDocument);

            return $this->downloadAttachmentResponse($doc);
        });
    }

    /**
     * Public preview of single document from share
     */
    public function previewSharedDocument(string $shareToken, string $productDocument)
    {
        $share = ProductDocumentShare::withoutGlobalScope(TenantScope::class)
            ->where('share_token', $shareToken)
            ->firstOrFail();

        return TenantManager::runAsTenant($share->tenant_id, function () use ($share, $productDocument) {
            $doc = $this->resolveAuthorizedSharedDocument($share, $productDocument);

            return $this->streamInlineResponse($doc);
        });
    }

    /**
     * Public ZIP download of all shared documents
     */
    public function downloadSharedZip(string $shareToken)
    {
        $share = ProductDocumentShare::withoutGlobalScope(TenantScope::class)
            ->where('share_token', $shareToken)
            ->firstOrFail();

        return TenantManager::runAsTenant($share->tenant_id, function () use ($share) {
            $share->load('product');
            if ($share->is_expired) {
                abort(410, 'This share link has expired.');
            }

            if ($share->has_password && ! request()->session()->get("doc_share_verified_{$share->id}")) {
                abort(403, 'Authentication required.');
            }

            $product = $share->product;
            $docs = $share->getDocuments();

            if ($docs->isEmpty()) {
                abort(404, 'No documents available to download.');
            }

            $zipFileName = sanitizeDownloadFilename(Str::slug($product->product_code ?: $product->product_name).'_Documentation.zip', 'documentation.zip');
            $tempZipPath = tempnam(sys_get_temp_dir(), 'shared_zip_');

            $zip = new ZipArchive;
            if ($zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                abort(500, 'Could not create ZIP file.');
            }

            $addedNames = [];
            foreach ($docs as $doc) {
                $safePath = normalizeSafeStoragePath($doc->file_path);
                if ($safePath === null) {
                    continue;
                }
                $docDisk = $this->getStorageDisk($safePath);
                if (Storage::disk($docDisk)->exists($safePath)) {
                    $content = Storage::disk($docDisk)->get($safePath);

                    $folder = match ($doc->document_type) {
                        ProductDocument::TYPE_PHOTO => 'Photos',
                        ProductDocument::TYPE_COA => 'COA',
                        ProductDocument::TYPE_SPECIFICATION => 'Specifications',
                        ProductDocument::TYPE_MSDS => 'MSDS',
                        default => 'Other_Documents',
                    };

                    $filename = sanitizeDownloadFilename($doc->file_name, 'document');
                    $zipEntryName = "{$folder}/{$filename}";

                    $counter = 1;
                    while (in_array($zipEntryName, $addedNames, true)) {
                        $pi = pathinfo($filename);
                        $nameOnly = $pi['filename'];
                        $ext = ! empty($pi['extension']) ? '.'.$pi['extension'] : '';
                        $zipEntryName = "{$folder}/{$nameOnly}_{$counter}{$ext}";
                        $counter++;
                    }

                    $addedNames[] = $zipEntryName;
                    $zip->addFromString($zipEntryName, $content);
                }
            }

            $zip->close();

            return response()->download($tempZipPath, $zipFileName, [
                'X-Content-Type-Options' => 'nosniff',
            ])->deleteFileAfterSend(true);
        });
    }
}
