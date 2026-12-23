@extends('layouts.app')

@section('title', $product->product_code . ' — ' . $product->product_name)

@section('content')
@php
    $primaryPhoto = $product->primaryPhoto;
    $summary = $product->document_badge_summary;
    $gstVal = (float) ($product->tax_rate_percent ?? 0);
    $gstFormatted = $gstVal == 0.0 ? '0%' : number_format($gstVal, 2) . '%';
    $photos = $photos ?? $product->documents->where('document_type', \App\Models\ProductDocument::TYPE_PHOTO)->sortBy('sort_order')->values();
    $techDocs = $documents ?? $product->documents->where('document_type', '!=', \App\Models\ProductDocument::TYPE_PHOTO)->sortByDesc('is_latest')->values();
    $allAssetsPayload = $photos->concat($techDocs)->map(fn ($asset) => [
        'id' => $asset->id,
        'label' => $asset->type_icon . ' ' . $asset->type_label . ': ' . $asset->file_name,
    ])->values();
    $dossierConfig = [
        'editProduct' => [
            'product_name' => $product->product_name,
            'product_code' => $product->product_code,
            'category_id' => $product->category_id !== null ? (string) $product->category_id : '',
            'hsn_code' => $product->hsn_code ?: '07129090',
            'standard_rate' => $product->standard_rate !== null ? (string) $product->standard_rate : '0',
            'tax_rate_percent' => $product->tax_rate_percent !== null ? (string) $product->tax_rate_percent : '5.00',
            'packaging' => $product->packaging ?: '',
            'is_active' => (bool) $product->is_active,
        ],
        'availableAssets' => $allAssetsPayload,
        'shareTitle' => 'Product Documentation - ' . ($product->product_code ?: $product->product_name),
        'selectedDocumentIds' => $allAssetsPayload->pluck('id')->values(),
        'shareCreateUrl' => route('products.documents.share.create', $product),
    ];
@endphp

<div class="space-y-6 pb-12" x-data="productDossierApp(@js($dossierConfig))">
    <!-- Breadcrumb & Navigation -->
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="flex items-center gap-2 text-xs text-neutral-500 font-medium">
            <a href="{{ route('products.index') }}" class="px-3 py-1.5 rounded-full bg-white hover:bg-neutral-100 text-neutral-700 font-bold border border-neutral-200/80 shadow-2xs transition-all flex items-center gap-1.5">
                <span>←</span>
                <span>Products Catalog</span>
            </a>
            <span class="text-neutral-300">/</span>
            <span class="text-neutral-900 font-bold font-mono">{{ $product->product_code }}</span>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <button type="button" @click="isEditModalOpen = true"
                class="px-4 py-1.5 bg-[#D7FF53] hover:bg-[#c8f043] text-[#091315] text-xs font-extrabold rounded-full shadow-2xs transition-all flex items-center gap-1.5 border border-[#c8f043] cursor-pointer">
                <span>✏️</span>
                <span>Edit Product</span>
            </button>
            @if($product->documents->count() > 0)
                <a href="{{ route('products.documents.download-all', $product) }}"
                    class="px-3.5 py-1.5 bg-white hover:bg-neutral-100 text-neutral-800 text-xs font-bold rounded-full transition-all flex items-center gap-1.5 border border-neutral-200">
                    <span>📦</span>
                    <span>Download All (ZIP)</span>
                </a>
            @endif
            <button type="button" @click="shareModalOpen = true"
                class="px-4 py-1.5 bg-[#091315] hover:bg-black text-[#D7FF53] text-xs font-black rounded-full shadow-2xs transition-all flex items-center gap-1.5 border border-neutral-800 cursor-pointer">
                <span>🔗</span>
                <span>Share Documents</span>
            </button>
        </div>
    </div>

    <!-- Product Summary Card -->
    <div class="bg-white rounded-3xl border border-neutral-200/80 p-5 sm:p-7 shadow-xs">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-6">
            <div class="flex items-start gap-4">
                <div class="w-16 h-16 sm:w-20 sm:h-20 rounded-2xl bg-neutral-100 border border-neutral-200 overflow-hidden flex items-center justify-center shrink-0">
                    @if($primaryPhoto)
                        <img src="{{ route('products.documents.preview', [$product, $primaryPhoto]) }}"
                            alt="{{ $product->product_name }}" class="w-full h-full object-cover">
                    @else
                        <span class="text-3xl">📦</span>
                    @endif
                </div>

                <div class="space-y-1">
                    <div class="flex items-center gap-2.5 flex-wrap">
                        <span class="font-mono text-xs font-black px-2.5 py-0.5 rounded-lg bg-neutral-100 text-neutral-800 border border-neutral-200">
                            {{ $product->product_code }}
                        </span>
                        <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                            {{ $product->category?->name ?? 'Product' }}
                        </span>
                        @if(!$product->is_active)
                            <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-neutral-100 text-neutral-500 border border-neutral-200">
                                Inactive
                            </span>
                        @endif
                        @if($product->hsn_code)
                            <span class="font-mono text-xs text-neutral-500">
                                HSN: <b class="text-neutral-800">{{ $product->hsn_code }}</b>
                            </span>
                        @endif
                    </div>
                    <h1 class="text-xl sm:text-2xl font-black text-neutral-900 font-display tracking-tight">
                        {{ $product->product_name }}
                    </h1>
                    <p class="text-xs text-neutral-500">
                        {{ $product->packaging ?: 'Standard export poly lined packaging' }}
                    </p>
                </div>
            </div>

            <!-- Rates & GST -->
            <div class="flex items-center gap-4 border-t md:border-t-0 pt-4 md:pt-0 border-neutral-100">
                <div class="md:text-right">
                    <span class="text-[10px] text-neutral-400 block font-bold uppercase tracking-wider">Reference Market Rate</span>
                    <span class="text-xl font-black text-neutral-900 font-display">₹{{ number_format((float) ($product->standard_rate ?? $product->current_rate_per_kg ?? 0), 2) }}</span>
                    <span class="text-[11px] text-neutral-500 block font-mono">/ KG (GST {{ $gstFormatted }})</span>
                </div>
            </div>
        </div>

        <!-- Document Badges Summary -->
        <div class="mt-5 pt-4 border-t border-neutral-100 flex items-center gap-2 flex-wrap text-xs">
            <span class="text-neutral-400 font-medium text-[11px]">Available Assets:</span>
            <span class="px-2.5 py-1 rounded-full font-bold font-mono text-[11px] {{ $summary['photos_count'] > 0 ? 'bg-indigo-50 text-indigo-700 border border-indigo-200' : 'bg-neutral-100 text-neutral-400' }}">
                📸 {{ $summary['photos_count'] }} Photo{{ $summary['photos_count'] === 1 ? '' : 's' }}
            </span>
            <span class="px-2.5 py-1 rounded-full font-bold text-[11px] {{ $summary['has_coa'] ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-neutral-100 text-neutral-400' }}">
                📜 COA {{ $summary['has_coa'] ? '✓' : '—' }}
            </span>
            <span class="px-2.5 py-1 rounded-full font-bold text-[11px] {{ $summary['has_spec'] ? 'bg-blue-50 text-blue-700 border border-blue-200' : 'bg-neutral-100 text-neutral-400' }}">
                📋 Spec Sheet {{ $summary['has_spec'] ? '✓' : '—' }}
            </span>
            <span class="px-2.5 py-1 rounded-full font-bold text-[11px] {{ $summary['has_msds'] ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-neutral-100 text-neutral-400' }}">
                🛡️ MSDS {{ $summary['has_msds'] ? '✓' : '—' }}
            </span>
        </div>
    </div>

    <!-- Photos Grid Section -->
    <div class="bg-white rounded-3xl border border-neutral-200/80 p-5 sm:p-7 shadow-xs space-y-4">
        <div class="flex items-center justify-between border-b border-neutral-100 pb-4">
            <div class="flex items-center gap-2">
                <span class="text-xl">📸</span>
                <div>
                    <h2 class="font-black text-base text-neutral-900 font-display">Product Photos &amp; Inspection Images</h2>
                    <p class="text-[11px] text-neutral-500">Visual quality reference for buyers and production team</p>
                </div>
            </div>
            <a href="{{ route('products.index') }}" class="text-xs text-neutral-500 hover:text-neutral-900 font-bold">Manage in Products →</a>
        </div>

        @if($photos->isEmpty())
            <div class="py-8 text-center text-xs text-neutral-400">
                No product photos uploaded yet. Manage photos in the Products catalog.
            </div>
        @else
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                @foreach($photos as $photo)
                    @php
                        $pUrl = route('products.documents.preview', [$product, $photo]);
                        $dUrl = route('products.documents.download', [$product, $photo]);
                    @endphp
                    <div class="bg-neutral-50 rounded-2xl border border-neutral-200 overflow-hidden group flex flex-col">
                        <div class="aspect-square w-full bg-neutral-100 relative cursor-pointer"
                            @click="openPreview(@js($pUrl), @js($photo->file_name), @js($photo->mime_type))">
                            <img src="{{ $pUrl }}" alt="{{ $photo->file_name }}" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300">
                            @if($photo->is_primary)
                                <span class="absolute top-2 left-2 px-2 py-0.5 rounded-full bg-[#091315] text-[#D7FF53] text-[9px] font-black uppercase font-mono shadow-xs border border-[#D7FF53]/30">
                                    ★ Primary
                                </span>
                            @endif
                        </div>
                        <div class="p-2.5 text-xs flex items-center justify-between gap-1 bg-white border-t border-neutral-100 mt-auto">
                            <div class="truncate">
                                <span class="font-bold text-neutral-800 block truncate text-[11px]">{{ $photo->file_name }}</span>
                                <span class="text-[10px] text-neutral-400 font-mono">{{ $photo->formatted_file_size }}</span>
                            </div>
                            <a href="{{ $dUrl }}" class="p-1.5 rounded-lg bg-neutral-100 hover:bg-neutral-200 text-neutral-700 shrink-0" title="Download">
                                ⬇
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <!-- Technical Documents Cards Section -->
    <div class="bg-white rounded-3xl border border-neutral-200/80 p-5 sm:p-7 shadow-xs space-y-4">
        <div class="flex items-center justify-between border-b border-neutral-100 pb-4">
            <div class="flex items-center gap-2">
                <span class="text-xl">📑</span>
                <div>
                    <h2 class="font-black text-base text-neutral-900 font-display">Technical Data Sheets &amp; Certificates</h2>
                    <p class="text-[11px] text-neutral-500">COA, Specifications, MSDS, and Compliance documents</p>
                </div>
            </div>
            <span class="text-xs font-mono font-bold px-2.5 py-0.5 rounded-full bg-neutral-100 text-neutral-700">
                {{ $techDocs->count() }} {{ $techDocs->count() === 1 ? 'File' : 'Files' }}
            </span>
        </div>

        @if($techDocs->isEmpty())
            <div class="py-8 text-center text-xs text-neutral-400">
                No technical documents uploaded yet.
            </div>
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach($techDocs as $doc)
                    @php
                        $pUrl = route('products.documents.preview', [$product, $doc]);
                        $dUrl = route('products.documents.download', [$product, $doc]);
                    @endphp
                    <div class="p-4 rounded-2xl bg-[#F5F6F8]/70 border border-neutral-200/80 hover:border-neutral-300 transition-all flex flex-col justify-between gap-3">
                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-bold border {{ $doc->type_badge_class }}">
                                    <span>{{ $doc->type_icon }}</span>
                                    <span>{{ $doc->type_label }}</span>
                                </span>

                                <div class="flex items-center gap-1.5">
                                    @if($doc->is_latest)
                                        <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-black uppercase font-mono">
                                            LATEST
                                        </span>
                                    @endif
                                    @if($doc->version)
                                        <span class="px-2 py-0.5 rounded-full bg-white border border-neutral-200 text-[10px] font-mono font-bold text-neutral-700">
                                            v{{ $doc->version }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            <div>
                                <h3 class="font-bold text-neutral-900 text-sm break-words">{{ $doc->file_name }}</h3>
                                @if($doc->notes)
                                    <p class="text-[11px] text-neutral-500 mt-1 italic">{{ $doc->notes }}</p>
                                @endif
                            </div>

                            <div class="flex items-center justify-between gap-2 pt-1 text-[11px]">
                                <div>
                                    @if($doc->valid_until)
                                        @if($doc->is_expired)
                                            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-800 font-bold">
                                                ⚠️ Expired ({{ $doc->valid_until->format('d M Y') }})
                                            </span>
                                        @elseif($doc->days_until_expiry !== null && $doc->days_until_expiry <= 30)
                                            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 font-bold">
                                                ⏳ Expires in {{ $doc->days_until_expiry }}d
                                            </span>
                                        @else
                                            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-800 font-bold">
                                                ✓ Valid to {{ $doc->valid_until->format('d M Y') }}
                                            </span>
                                        @endif
                                    @else
                                        <span class="text-neutral-400 font-mono">No Expiry</span>
                                    @endif
                                </div>
                                <span class="font-mono text-neutral-500">{{ $doc->formatted_file_size }}</span>
                            </div>
                        </div>

                        <div class="pt-3 border-t border-neutral-200/70 flex items-center justify-end gap-2">
                            <button type="button"
                                @click="openPreview(@js($pUrl), @js($doc->file_name), @js($doc->mime_type))"
                                class="px-3 py-1.5 rounded-xl bg-white hover:bg-neutral-100 text-neutral-800 border border-neutral-200 font-bold text-xs inline-flex items-center gap-1 cursor-pointer">
                                👁️ Preview
                            </button>
                            <a href="{{ $dUrl }}"
                                class="px-3 py-1.5 rounded-xl bg-[#091315] hover:bg-black text-[#D7FF53] font-bold text-xs inline-flex items-center gap-1">
                                ⬇ Download
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <!-- Active Shares List Section -->
    @if($product->shares->count() > 0)
        <div class="bg-white rounded-3xl border border-neutral-200/80 p-5 sm:p-7 shadow-xs space-y-4">
            <div class="flex items-center justify-between border-b border-neutral-100 pb-4">
                <div class="flex items-center gap-2">
                    <span class="text-xl">🔗</span>
                    <div>
                        <h2 class="font-black text-base text-neutral-900 font-display">Active Shared Client Links</h2>
                        <p class="text-[11px] text-neutral-500">Public tokens generated for buyers</p>
                    </div>
                </div>
            </div>

            <div class="divide-y divide-neutral-100">
                @foreach($product->shares as $share)
                    <div class="py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                        <div class="space-y-1">
                            <div class="flex items-center gap-2">
                                <span class="font-bold text-neutral-900">{{ $share->title }}</span>
                                @if($share->is_expired)
                                    <span class="px-2 py-0.5 rounded-full bg-rose-100 text-rose-800 text-[10px] font-bold">Expired</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-bold">Active</span>
                                @endif
                                @if($share->has_password)
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-bold">🔒 Protected</span>
                                @endif
                            </div>
                            <div class="text-[11px] text-neutral-400 font-mono flex items-center gap-3">
                                <span>Expires: {{ $share->expires_at ? $share->expires_at->format('d M Y H:i') : 'Never' }}</span>
                                <span>•</span>
                                <span>Views: {{ $share->views_count }}</span>
                            </div>
                        </div>

                        <div class="flex items-center gap-2">
                            <button type="button" @click="copyShareUrl(@js(route('products.documents.shared', $share->share_token)))"
                                class="px-3 py-1 bg-neutral-100 hover:bg-neutral-200 text-neutral-800 font-bold rounded-lg text-xs cursor-pointer">
                                📋 Copy
                            </button>
                            <a href="{{ route('products.documents.shared', $share->share_token) }}" target="_blank"
                                class="px-3 py-1 bg-neutral-100 hover:bg-neutral-200 text-neutral-800 font-bold rounded-lg text-xs">
                                Open Portal ↗
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Edit Product Modal -->
    <template x-teleport="body">
        <div x-show="isEditModalOpen" x-cloak
            class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isEditModalOpen = false"
                class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 max-w-xl w-full overflow-hidden max-h-[92vh] flex flex-col text-xs">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center text-lg font-bold">
                            ✏️
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Edit Product Master</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">{{ $product->product_code }}</p>
                        </div>
                    </div>
                    <button type="button" @click="isEditModalOpen = false"
                        class="text-neutral-400 hover:text-white p-1 rounded-lg text-sm cursor-pointer">✕</button>
                </div>

                <form action="{{ route('products.update', $product) }}" method="POST"
                    class="p-4 sm:p-5 space-y-3.5 text-xs overflow-y-auto flex-1 touch-scroll">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="block font-bold text-neutral-700 mb-1">Product Description &amp; Cut *</label>
                            <input type="text" name="product_name" x-model="editProduct.product_name" required
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315]">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Export SKU Code</label>
                            <input type="text" name="product_code" x-model="editProduct.product_code"
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-mono font-bold uppercase focus:ring-2 focus:ring-[#091315]">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Category</label>
                            <select name="category_id" x-model="editProduct.category_id"
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-bold bg-white focus:ring-2 focus:ring-[#091315]">
                                <option value="">Preserve existing / Auto-detect</option>
                                @foreach($categories as $cat)
                                    <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">HSN Code (GST Tariff)</label>
                            <input type="text" name="hsn_code" x-model="editProduct.hsn_code"
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-mono font-bold focus:ring-2 focus:ring-[#091315]">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Market Reference Rate / KG (₹) *</label>
                            <input type="number" step="0.01" min="0" name="standard_rate" x-model="editProduct.standard_rate" required
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315]">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GST Tax Rate (%) *</label>
                            <input type="number" step="0.01" min="0" max="100" name="tax_rate_percent" x-model="editProduct.tax_rate_percent" required
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315]">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Packaging Spec</label>
                        <input type="text" name="packaging" x-model="editProduct.packaging"
                            class="w-full px-3 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315]">
                    </div>

                    <div class="pt-1">
                        <input type="hidden" name="is_active" value="0">
                        <label class="inline-flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="is_active" value="1" x-model="editProduct.is_active"
                                class="rounded text-[#091315] focus:ring-[#091315]">
                            <span class="font-bold text-neutral-700">Active SKU in Catalog</span>
                        </label>
                    </div>

                    <div class="pt-4 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isEditModalOpen = false"
                            class="px-4 py-2 text-xs font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit"
                            class="px-5 py-2 text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs cursor-pointer border border-[#c8f043]">
                            Update Product
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Share Documents Modal -->
    <template x-teleport="body">
        <div x-show="shareModalOpen" x-cloak
            class="fixed inset-0 z-[110] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="shareModalOpen = false"
                class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 max-w-lg w-full overflow-hidden max-h-[92vh] flex flex-col text-xs">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center text-lg font-bold">
                            🔗
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Share Product Documents</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Secure, time-limited customer portal link</p>
                        </div>
                    </div>
                    <button type="button" @click="shareModalOpen = false"
                        class="text-neutral-400 hover:text-white p-1 rounded-lg text-sm cursor-pointer">✕</button>
                </div>

                <div class="p-4 sm:p-5 space-y-4 overflow-y-auto flex-1 touch-scroll">
                    <form @submit.prevent="generateShareLink()" class="space-y-3.5">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Share Title</label>
                            <input type="text" x-model="shareForm.title" required
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315]">
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Link Expiry</label>
                                <select x-model="shareForm.expires_in"
                                    class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-bold bg-neutral-50 focus:ring-2 focus:ring-[#091315]">
                                    <option value="24h">24 Hours (1 Day)</option>
                                    <option value="7d">7 Days (Standard)</option>
                                    <option value="30d">30 Days</option>
                                    <option value="90d">90 Days</option>
                                    <option value="never">Never (Permanent)</option>
                                </select>
                            </div>
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Optional PIN / Password</label>
                                <input type="password" x-model="shareForm.password" placeholder="Leave empty for public"
                                    class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-mono focus:ring-2 focus:ring-[#091315]">
                            </div>
                        </div>

                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Buyer / Recipient Email (Optional)</label>
                            <input type="email" x-model="shareForm.recipient_email" placeholder="buyer@client.com"
                                class="w-full px-3 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315]">
                        </div>

                        <div>
                            <div class="flex items-center justify-between mb-1.5">
                                <label class="font-bold text-neutral-700">Select Assets to Include:</label>
                                <button type="button" @click="toggleSelectAll()" class="text-blue-600 font-bold hover:underline text-[11px]">
                                    <span x-text="isAllSelected ? 'Deselect All' : 'Select All'"></span>
                                </button>
                            </div>
                            <div class="max-h-36 overflow-y-auto p-2 bg-neutral-50 rounded-2xl border border-neutral-200 space-y-1.5 touch-scroll">
                                <template x-for="item in availableAssets" :key="item.id">
                                    <label class="flex items-center gap-2 p-1.5 hover:bg-white rounded-lg cursor-pointer transition-colors">
                                        <input type="checkbox" :value="item.id" x-model="shareForm.selected_document_ids"
                                            class="rounded text-[#091315] focus:ring-[#091315]">
                                        <span class="truncate text-[11px] font-medium text-neutral-800" x-text="item.label"></span>
                                    </label>
                                </template>
                            </div>
                        </div>

                        <button type="submit" :disabled="isGeneratingShare"
                            class="w-full py-2.5 px-4 bg-[#091315] hover:bg-black text-[#D7FF53] font-black text-xs rounded-xl shadow-xs flex items-center justify-center gap-1.5 cursor-pointer disabled:opacity-50">
                            <span x-show="!isGeneratingShare">🔗 Generate Secure Share Link</span>
                            <span x-show="isGeneratingShare">Generating...</span>
                        </button>
                    </form>

                    <div x-show="newShareUrl" class="p-4 bg-emerald-50 rounded-2xl border border-emerald-200 space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-emerald-900 text-xs">✓ Share Link Created!</span>
                            <span class="text-[10px] text-emerald-700 font-mono" x-text="'Valid to: ' + newShareExpiry"></span>
                        </div>
                        <div class="flex items-center gap-2">
                            <input type="text" readonly :value="newShareUrl"
                                class="flex-1 px-3 py-2 text-xs font-mono bg-white border border-emerald-300 rounded-xl">
                            <button type="button" @click="copyShareUrl(newShareUrl)"
                                class="px-3 py-2 bg-[#091315] hover:bg-black text-[#D7FF53] font-bold text-xs rounded-xl cursor-pointer shrink-0">
                                <span x-text="copiedFeedback ? 'Copied!' : 'Copy'"></span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </template>

    <!-- Inline Preview Modal -->
    <template x-teleport="body">
        <div x-show="previewModalOpen" x-cloak
            class="fixed inset-0 z-50 bg-black/80 backdrop-blur-sm flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="previewModalOpen = false"
                class="bg-white rounded-3xl shadow-2xl border border-neutral-800 w-full max-w-5xl h-[90vh] flex flex-col overflow-hidden">
                <div class="px-5 py-3.5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5 truncate">
                        <span class="text-lg">📄</span>
                        <h3 class="font-bold text-sm text-white truncate font-display" x-text="previewDoc ? previewDoc.name : 'Preview'"></h3>
                    </div>
                    <button type="button" @click="previewModalOpen = false"
                        class="text-neutral-400 hover:text-white p-1 rounded-lg text-lg cursor-pointer">✕</button>
                </div>
                <div class="flex-1 bg-neutral-100 relative overflow-hidden flex items-center justify-center p-2">
                    <template x-if="previewType === 'image'">
                        <img :src="previewDoc.url" :alt="previewDoc.name" class="max-h-full max-w-full object-contain rounded-xl shadow-md">
                    </template>
                    <template x-if="previewType === 'pdf' || previewType === 'frame'">
                        <iframe :src="previewDoc.url" class="w-full h-full rounded-xl border border-neutral-200 bg-white"></iframe>
                    </template>
                </div>
            </div>
        </div>
    </template>
</div>

<script>
function productDossierApp(config) {
    return {
        activeTab: 'documents',
        previewModalOpen: false,
        previewDoc: null,
        previewType: '',
        isEditModalOpen: false,
        editProduct: config.editProduct || {
            product_name: '',
            product_code: '',
            category_id: '',
            hsn_code: '07129090',
            standard_rate: '0',
            tax_rate_percent: '5.00',
            packaging: '',
            is_active: true
        },
        shareModalOpen: false,
        availableAssets: config.availableAssets || [],
        shareForm: {
            title: config.shareTitle || '',
            recipient_email: '',
            expires_in: '7d',
            password: '',
            selected_document_ids: config.selectedDocumentIds || []
        },
        isGeneratingShare: false,
        newShareUrl: '',
        newShareExpiry: '',
        copiedFeedback: false,
        get isAllSelected() {
            return this.availableAssets.length > 0 && this.shareForm.selected_document_ids.length === this.availableAssets.length;
        },
        toggleSelectAll() {
            this.shareForm.selected_document_ids = this.isAllSelected
                ? []
                : this.availableAssets.map((a) => a.id);
        },
        openPreview(url, name, mime) {
            this.previewDoc = { url, name, mime };
            this.previewType = (mime && mime.includes('pdf'))
                ? 'pdf'
                : ((mime && mime.includes('image')) ? 'image' : 'frame');
            this.previewModalOpen = true;
        },
        async generateShareLink() {
            this.isGeneratingShare = true;
            try {
                const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const res = await fetch(config.shareCreateUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': token,
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify(this.shareForm)
                });
                const data = await res.json();
                if (data.success) {
                    this.newShareUrl = data.share_url;
                    this.newShareExpiry = data.expires_at;
                } else {
                    alert(data.message || 'Failed to generate share link');
                }
            } catch (err) {
                console.error(err);
                alert('Failed to generate share link.');
            } finally {
                this.isGeneratingShare = false;
            }
        },
        setCopiedFeedback(isCopied) {
            this.copiedFeedback = Boolean(isCopied);
        },
        copyShareUrl(url) {
            navigator.clipboard.writeText(url).then(() => {
                this.setCopiedFeedback(true);
                setTimeout(() => {
                    this.setCopiedFeedback(false);
                }, 2000);
            }).catch(() => {
                prompt('Copy link:', url);
            });
        }
    };
}
</script>
@endsection
