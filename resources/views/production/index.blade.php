@extends('layouts.app')

@section('title', 'Production Batches & Raw Material Consumption')

@section('content')
<div class="space-y-6" x-data="productionPageApp()">
    <!-- Header -->
    <div class="bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-600 border border-neutral-200/80 font-mono uppercase tracking-wider">Manufacturing</span>
                <span class="text-xs text-neutral-300">·</span>
                <span class="text-xs text-neutral-500 font-medium">{{ $totalBatchesCount }} Registered Batches</span>
            </div>
            <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Production Batches &amp; Godown Stocks</h2>
            <p class="text-xs text-neutral-500 mt-1 max-w-2xl">
                Real-time finished goods stock across product SKUs, moisture QA test logs, and batch availability.
            </p>
        </div>

        <button
            @click="isNewBatchOpen = true"
            class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer shrink-0 active:scale-95"
        >
            <span>+</span>
            <span>Register Production Batch</span>
        </button>
    </div>

    <!-- KPIs -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white p-5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider font-mono block">Total Finished Goods</span>
            <p class="text-2xl font-black text-neutral-900 font-display mt-1">{{ number_format($totalStockKg) }} KG</p>
            <p class="text-[11px] text-emerald-600 font-bold mt-0.5">Available across plant godowns</p>
        </div>

        <div class="bg-white p-5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider font-mono block">Active QA Batches</span>
            <p class="text-2xl font-black text-neutral-900 font-display mt-1">{{ number_format($totalBatchesCount) }} Batches</p>
            <p class="text-[11px] text-neutral-500 font-bold mt-0.5">Export Grade Quality Logs</p>
        </div>

        <div class="bg-white p-5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider font-mono block">Low Stock Threshold Alerts</span>
            <p class="text-2xl font-black font-display mt-1 {{ $lowStockCount > 0 ? 'text-amber-600' : 'text-emerald-600' }}">{{ $lowStockCount }} SKUs</p>
            <p class="text-[11px] text-neutral-500 font-bold mt-0.5">At or below minimum threshold</p>
        </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 shadow-2xs">
        <form method="GET" action="{{ route('production.index') }}" class="flex flex-col md:flex-row items-stretch md:items-center justify-between gap-3 text-xs">
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-neutral-400">🔍</span>
                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by batch number, lot number, SKU, product name, or godown..."
                    class="w-full pl-9 pr-8 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-medium text-neutral-800 placeholder-neutral-400 focus:bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden transition-all text-xs"
                >
                @if(!empty($search))
                    <a href="{{ route('production.index', array_filter(['status' => $status !== 'ALL' ? $status : null])) }}"
                        class="absolute inset-y-0 right-0 pr-3 flex items-center text-neutral-400 hover:text-neutral-700">✕</a>
                @endif
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <select name="status" onchange="this.form.submit()"
                    class="px-3.5 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 text-xs focus:ring-2 focus:ring-[#091315] focus:outline-hidden cursor-pointer">
                    <option value="ALL" {{ $status === 'ALL' ? 'selected' : '' }}>Status: All Batches</option>
                    <option value="QUALITY_APPROVED" {{ $status === 'QUALITY_APPROVED' ? 'selected' : '' }}>Quality Approved</option>
                    <option value="QUALITY_CHECK" {{ $status === 'QUALITY_CHECK' ? 'selected' : '' }}>Quality Check</option>
                    <option value="IN_PROCESS" {{ $status === 'IN_PROCESS' ? 'selected' : '' }}>In Process</option>
                    <option value="PACKED" {{ $status === 'PACKED' ? 'selected' : '' }}>Packed</option>
                    <option value="EXHAUSTED" {{ $status === 'EXHAUSTED' ? 'selected' : '' }}>Exhausted</option>
                </select>

                <button type="submit"
                    class="px-4 py-2.5 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black transition-all cursor-pointer">
                    Apply
                </button>

                @if(!empty($search) || ($status !== 'ALL' && !empty($status)))
                    <a href="{{ route('production.index') }}"
                        class="px-3 py-2.5 rounded-xl text-xs font-semibold text-neutral-500 hover:text-neutral-800 hover:bg-neutral-100 transition-all">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- Inventory Stocks Cards Section -->
    <div class="space-y-4">
        <div class="flex items-center justify-between px-1">
            <div>
                <h3 class="font-black text-base text-neutral-900 font-display">Current Godown Inventory Stock</h3>
                <p class="text-[11px] text-neutral-500">Live finished goods balance per SKU</p>
            </div>
            <span class="text-xs font-mono font-bold px-2.5 py-1 rounded-full bg-white border border-neutral-200/80 text-neutral-700">
                {{ $stocks->count() }} {{ $stocks->count() === 1 ? 'SKU' : 'SKUs' }}
            </span>
        </div>

        @if($stocks->isEmpty())
            <div class="p-10 text-center bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 shadow-2xs space-y-2">
                <div class="w-12 h-12 rounded-2xl bg-[#F5F6F8] text-neutral-400 flex items-center justify-center mx-auto text-xl">📦</div>
                <h4 class="font-extrabold text-sm text-neutral-900 font-display">No Inventory Stock Records</h4>
                <p class="text-xs text-neutral-500 max-w-sm mx-auto">
                    Register a production batch to initialize godown inventory stock for a product SKU.
                </p>
            </div>
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                @foreach($stocks as $st)
                    @php
                        $isSufficient = (float) $st->current_stock_qty > (float) $st->min_threshold_qty;
                        $catSlug = strtolower($st->product?->category?->slug ?? '');
                        $catClass = match (true) {
                            str_contains($catSlug, 'garlic') => 'bg-amber-50 text-amber-800 border-amber-200/80',
                            str_contains($catSlug, 'onion') => 'bg-rose-50 text-rose-800 border-rose-200/80',
                            default => 'bg-emerald-50 text-emerald-800 border-emerald-200/80',
                        };
                    @endphp
                    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:shadow-md transition-all p-5 flex flex-col justify-between gap-4">
                        <div class="space-y-3">
                            <div class="flex items-start justify-between gap-2">
                                <div class="space-y-1 min-w-0">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        @if($st->product)
                                            <a href="{{ route('products.show', $st->product) }}"
                                                class="px-2 py-0.5 rounded-lg bg-[#F5F6F8] hover:bg-[#D7FF53] text-neutral-900 border border-neutral-200/80 font-mono font-black text-xs transition-colors">
                                                {{ $st->product->product_code }}
                                            </a>
                                        @endif
                                        <span class="text-[10px] font-bold px-2 py-0.5 rounded-full border {{ $catClass }}">
                                            {{ $st->product?->category?->name ?? 'Dehydrated' }}
                                        </span>
                                    </div>
                                    <h4 class="font-extrabold text-sm text-neutral-900 font-display leading-snug">
                                        {{ $st->product?->product_name ?? 'Product' }}
                                    </h4>
                                </div>

                                @if($isSufficient)
                                    <span class="text-[10px] font-bold px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 uppercase shrink-0">
                                        Sufficient
                                    </span>
                                @else
                                    <span class="text-[10px] font-bold px-2.5 py-1 rounded-full bg-amber-50 text-amber-800 border border-amber-200 uppercase shrink-0">
                                        Reorder Soon
                                    </span>
                                @endif
                            </div>

                            <div class="grid grid-cols-2 gap-2 p-3 rounded-2xl bg-[#F5F6F8] border border-neutral-200/60 text-xs">
                                <div>
                                    <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Available Stock</span>
                                    <span class="font-black text-neutral-900 font-display text-base">{{ number_format((float) $st->current_stock_qty) }} KG</span>
                                </div>
                                <div class="text-right">
                                    <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Standard Rate / KG</span>
                                    <span class="font-bold text-neutral-800 text-sm">{{ formatINR($st->product?->standard_rate ?? 0) }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="pt-3 border-t border-neutral-100 flex items-center justify-between gap-2 text-[11px] text-neutral-500">
                            <span class="truncate">🏭 {{ $st->godown_location ?: 'Main Plant Godown' }}</span>
                            <span class="font-mono shrink-0">Min: {{ number_format((float) $st->min_threshold_qty) }} KG</span>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <!-- Production Batches Cards Section -->
    <div class="space-y-4">
        <div class="flex items-center justify-between px-1">
            <div>
                <h3 class="font-black text-base text-neutral-900 font-display">Production &amp; QA Batch Log</h3>
                <p class="text-[11px] text-neutral-500">Batch output, moisture readings, sensory grading, and raw material lots</p>
            </div>
            <span class="text-xs font-mono font-bold px-2.5 py-1 rounded-full bg-white border border-neutral-200/80 text-neutral-700">
                {{ $batches->total() }} {{ $batches->total() === 1 ? 'Batch' : 'Batches' }}
            </span>
        </div>

        @if($batches->isEmpty())
            <div class="p-10 text-center bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 shadow-2xs space-y-3">
                <div class="w-12 h-12 rounded-2xl bg-[#F5F6F8] text-neutral-400 flex items-center justify-center mx-auto text-xl">⚙️</div>
                <h4 class="font-extrabold text-sm text-neutral-900 font-display">No Production Batches Found</h4>
                <p class="text-xs text-neutral-500 max-w-sm mx-auto">
                    @if(!empty($search) || ($status !== 'ALL' && !empty($status)))
                        No batches match your search or status filter.
                    @else
                        Register your first quality-approved production batch to track plant output.
                    @endif
                </p>
                <button @click="isNewBatchOpen = true"
                    class="px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] cursor-pointer">
                    + Register Production Batch
                </button>
            </div>
        @else
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach($batches as $batch)
                    @php
                        $batchStatusBadge = match ($batch->status) {
                            'QUALITY_APPROVED' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                            'QUALITY_CHECK' => 'bg-amber-50 text-amber-800 border-amber-200',
                            'PACKED' => 'bg-blue-50 text-blue-700 border-blue-200',
                            'EXHAUSTED' => 'bg-neutral-100 text-neutral-600 border-neutral-200',
                            default => 'bg-indigo-50 text-indigo-700 border-indigo-200',
                        };
                    @endphp
                    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:shadow-md transition-all p-5 flex flex-col justify-between gap-4">
                        <div class="space-y-3">
                            <div class="flex items-start justify-between gap-2 border-b border-neutral-100 pb-3">
                                <div class="space-y-1 min-w-0">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span class="font-mono text-xs font-black px-2.5 py-0.5 rounded-lg bg-[#091315] text-[#D7FF53]">
                                            {{ $batch->batch_number }}
                                        </span>
                                        @if($batch->product)
                                            <a href="{{ route('products.show', $batch->product) }}"
                                                class="font-mono text-[11px] font-bold px-2 py-0.5 rounded-lg bg-[#F5F6F8] hover:bg-neutral-200 text-neutral-700 border border-neutral-200/80">
                                                {{ $batch->product->product_code }}
                                            </a>
                                        @endif
                                    </div>
                                    <h4 class="font-extrabold text-sm text-neutral-900 font-display">
                                        {{ $batch->product?->product_name ?? 'Product' }}
                                    </h4>
                                </div>

                                <span class="text-[10px] font-bold px-2.5 py-1 rounded-full border uppercase shrink-0 {{ $batchStatusBadge }}">
                                    {{ str_replace('_', ' ', $batch->status) }}
                                </span>
                            </div>

                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 p-3 rounded-2xl bg-[#F5F6F8] border border-neutral-200/60 text-xs">
                                <div>
                                    <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Batch Qty</span>
                                    <span class="font-black text-neutral-900">{{ number_format((float) $batch->batch_qty) }} KG</span>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Available</span>
                                    <span class="font-black text-emerald-700">{{ number_format((float) $batch->available_qty) }} KG</span>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Moisture</span>
                                    <span class="font-mono font-bold text-neutral-800">{{ number_format((float) $batch->moisture_percentage, 1) }}%</span>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Raw Lot</span>
                                    <span class="font-mono font-bold text-neutral-800 truncate block">{{ $batch->raw_lot_number ?: '—' }}</span>
                                </div>
                            </div>

                            @if($batch->notes)
                                <p class="text-[11px] text-neutral-600 bg-neutral-50 rounded-xl p-2.5 border border-neutral-100">
                                    {{ $batch->notes }}
                                </p>
                            @endif
                        </div>

                        <div class="pt-3 border-t border-neutral-100 flex items-center justify-between gap-2 text-[11px] text-neutral-500">
                            <span class="font-semibold text-neutral-700">🏅 {{ $batch->sensory_grade ?: 'Standard Grade' }}</span>
                            <span class="font-mono">{{ $batch->production_date ? $batch->production_date->format('d M Y, h:i A') : '' }}</span>
                        </div>
                    </div>
                @endforeach
            </div>

            <x-pagination :paginator="$batches" label="batches" />
        @endif
    </div>

    <!-- Register Batch Modal -->
    <template x-teleport="body">
        <div x-show="isNewBatchOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewBatchOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            ⚙️
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Register Production Batch</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Quality-Approved Dehydration Run</p>
                        </div>
                    </div>
                    <button type="button" @click="isNewBatchOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors p-1">✕</button>
                </div>
                <form action="{{ route('production.batch.store') }}" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1 touch-scroll">
                    @csrf
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Product Cut</label>
                        <select name="product_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                            @foreach($products as $p)
                                <option value="{{ $p->id }}">{{ $p->product_name }} ({{ $p->product_code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Batch Output Qty (KG)</label>
                            <input type="number" min="10" step="0.01" name="batch_qty" value="5000" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Moisture % (QA Test)</label>
                            <input type="number" min="0" max="100" step="0.1" name="moisture_percentage" value="4.8" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Sensory Grade</label>
                            <input type="text" name="sensory_grade" value="Premium Export Grade A+" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Raw Material Lot No.</label>
                            <input type="text" name="raw_lot_number" placeholder="LOT-BHAV-0826" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">QA / Production Notes</label>
                        <textarea name="notes" rows="2" placeholder="Optional inspection notes..." class="w-full p-2.5 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden"></textarea>
                    </div>
                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isNewBatchOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer">Register Batch &amp; Add Stock</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function productionPageApp() {
        return {
            isNewBatchOpen: false
        }
    }
</script>
@endsection
