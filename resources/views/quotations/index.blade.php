@extends('layouts.app')

@section('title', 'Quotations & Estimates')

@section('content')
<div class="space-y-6 pb-12" x-data="quotationsPageApp()">
    <!-- 1. Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div class="flex items-center gap-3">
            <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center font-black text-base shrink-0 shadow-xs border border-neutral-800 font-display">
                📄
            </div>
            <div>
                <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Quotations & Estimates</h2>
                <p class="text-xs text-neutral-500 mt-0.5">
                    Create formal commercial price quotations with packaging specs, GST rates, validity windows, and 1-click PO conversion.
                </p>
            </div>
        </div>

        @can('create', \App\Models\Quotation::class)
            <button
                type="button"
                @click="openNewModal()"
                class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer active:scale-95 shrink-0"
            >
                <span class="font-black text-sm leading-none">+</span>
                <span>Create New Quotation</span>
            </button>
        @endcan
    </div>

    <!-- 2. KPI Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider block font-mono">Total Quotations</span>
            <p class="text-2xl font-black text-neutral-900 mt-1 font-display">{{ $totalQuotationsCount }}</p>
            <span class="text-[11px] text-neutral-500 font-mono">Commercial proposals</span>
        </div>
        <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
            <span class="text-[10px] font-bold text-amber-600 uppercase tracking-wider block font-mono">Active / Sent</span>
            <p class="text-2xl font-black text-amber-700 mt-1 font-display">{{ $sentCount }}</p>
            <span class="text-[11px] text-neutral-500 font-mono">Awaiting PO confirmation</span>
        </div>
        <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
            <span class="text-[10px] font-bold text-emerald-700 uppercase tracking-wider block font-mono">Converted to PO</span>
            <p class="text-2xl font-black text-emerald-600 mt-1 font-display">{{ $acceptedCount }}</p>
            <span class="text-[11px] text-neutral-500 font-mono">Accepted contracts</span>
        </div>
        <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider block font-mono">Total Quoted Value</span>
            <p class="text-2xl font-black text-neutral-900 mt-1 font-display">{{ formatINR($totalQuotedValue) }}</p>
            <span class="text-[11px] text-neutral-500 font-mono">Incl. applicable GST</span>
        </div>
    </div>

    <!-- 3. Search & Status Filters -->
    <div class="bg-white p-3.5 sm:p-5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] flex flex-col lg:flex-row lg:items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-1.5">
            @foreach(['ALL' => 'All', 'SENT' => 'Sent', 'DRAFT' => 'Draft', 'ACCEPTED' => 'Accepted', 'REJECTED' => 'Rejected'] as $stKey => $stLabel)
                <a href="{{ route('quotations.index', array_filter(['q' => $search, 'status' => $stKey !== 'ALL' ? $stKey : null])) }}"
                   class="px-3.5 py-1.5 rounded-full text-xs font-bold transition-all font-display {{ $status === $stKey ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'bg-[#F5F6F8] text-neutral-600 hover:text-neutral-900 border border-neutral-200/80' }}">
                    {{ $stLabel }}
                </a>
            @endforeach
        </div>

        <form method="GET" action="{{ route('quotations.index') }}" class="flex items-center gap-2 w-full lg:max-w-md">
            @if($status !== 'ALL')
                <input type="hidden" name="status" value="{{ $status }}">
            @endif
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-neutral-400 text-xs">🔍</span>
                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search quote #, company, contact, product..."
                    class="w-full pl-8 pr-7 py-2 border border-neutral-200/80 rounded-full text-xs bg-[#F5F6F8] focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-[#091315]"
                >
                @if($search !== '')
                    <a href="{{ route('quotations.index', array_filter(['status' => $status !== 'ALL' ? $status : null])) }}" class="absolute inset-y-0 right-0 pr-2.5 flex items-center text-neutral-400 hover:text-neutral-700 text-xs">✕</a>
                @endif
            </div>
            <button type="submit" class="px-4 py-2 rounded-full text-xs font-bold text-white bg-[#091315] hover:bg-black cursor-pointer shrink-0">
                Search
            </button>
        </form>
    </div>

    <!-- 4. Quotations Responsive Card Grid (Zero Tables) -->
    <div class="space-y-4">
        @forelse($quotations as $q)
            @php
                $gstRateValue = $q->gst_rate !== null ? (float) $q->gst_rate : ($q->tax_rate !== null ? (float) $q->tax_rate : ((float) $q->subtotal > 0 ? round(((float) $q->tax_amount / (float) $q->subtotal) * 100, 2) : 5.0));
                $validityDays = ($q->quotation_date && $q->valid_until) ? max(1, (int) $q->quotation_date->diffInDays($q->valid_until)) : 14;
                $quotePayload = [
                    'public_id' => $q->public_id,
                    'quotation_number' => $q->quotation_number,
                    'customer_public_id' => $q->customer?->public_id ?? '',
                    'lead_public_id' => $q->lead?->public_id ?? '',
                    'recipient_company' => $q->recipient_company,
                    'recipient_name' => $q->recipient_name ?? '',
                    'recipient_phone' => $q->recipient_phone ?? '',
                    'recipient_email' => $q->recipient_email ?? '',
                    'validity_days' => $validityDays,
                    'gst_rate' => $gstRateValue,
                    'payment_terms' => $q->payment_terms ?? '',
                    'freight_terms' => $q->freight_terms ?? '',
                    'delivery_timeline' => $q->delivery_timeline ?? '',
                    'status' => $q->status,
                    'notes' => $q->notes ?? '',
                    'items' => $q->items->map(fn ($it) => [
                        'product_public_id' => $it->product?->public_id ?? '',
                        'quantity' => (float) $it->quantity,
                        'rate' => (float) $it->rate,
                        'packaging' => $it->packaging ?? '',
                    ])->values()->all(),
                ];
            @endphp

            <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 hover:border-neutral-400 shadow-[0_2px_12px_rgba(0,0,0,0.02)] transition-all p-4 sm:p-6 space-y-4">
                <!-- Card Top Row -->
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-3 border-b border-neutral-100 pb-4">
                    <div class="flex items-start gap-3.5">
                        <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] font-black flex items-center justify-center text-xs shrink-0 border border-neutral-800 font-mono">
                            QT
                        </div>
                        <div class="space-y-1">
                            <div class="flex items-center gap-2 flex-wrap">
                                <a href="{{ route('quotations.show', $q) }}" class="font-mono font-black text-base text-neutral-900 hover:underline">
                                    {{ $q->quotation_number }}
                                </a>
                                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase font-mono border {{ $q->status === 'ACCEPTED' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : ($q->status === 'REJECTED' ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-amber-50 text-amber-800 border-amber-200') }}">
                                    {{ $q->status }}
                                </span>
                                <span class="text-[11px] text-neutral-400 font-mono">
                                    Issued: <b class="text-neutral-700">{{ $q->quotation_date?->format('d M Y') ?? '—' }}</b>
                                    @if($q->valid_until)
                                        · Valid Until: <b class="text-neutral-700">{{ $q->valid_until->format('d M Y') }}</b>
                                    @endif
                                </span>
                            </div>

                            <div class="flex items-center gap-2 text-xs flex-wrap">
                                @if($q->customer)
                                    <a href="{{ route('customers.show', $q->customer) }}" class="font-black text-neutral-900 hover:underline font-display">
                                        {{ $q->recipient_company }}
                                    </a>
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-800 text-[10px] font-mono font-bold border border-emerald-200">Linked Client</span>
                                @else
                                    <span class="font-black text-neutral-900 font-display">{{ $q->recipient_company }}</span>
                                @endif
                                @if($q->recipient_name)
                                    <span class="text-neutral-300">•</span>
                                    <span class="text-neutral-500">Attn: <b class="text-neutral-700">{{ $q->recipient_name }}</b></span>
                                @endif
                                @if($q->salesperson)
                                    <span class="text-neutral-300">•</span>
                                    <span class="text-[11px] font-mono text-neutral-500">Rep: <b class="text-neutral-700">{{ $q->salesperson->name }}</b></span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <!-- Quote Totals -->
                    <div class="flex items-center gap-4 md:text-right">
                        <div class="p-3 rounded-2xl bg-[#F5F6F8] border border-neutral-200/70">
                            <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">Subtotal</span>
                            <span class="font-mono font-bold text-xs text-neutral-800">{{ formatINR($q->subtotal) }}</span>
                        </div>
                        <div class="p-3 rounded-2xl bg-[#F5F6F8] border border-neutral-200/70">
                            <span class="text-[10px] font-bold uppercase text-neutral-400 font-mono block">GST ({{ rtrim(rtrim(number_format($gstRateValue, 2), '0'), '.') }}%)</span>
                            <span class="font-mono font-bold text-xs text-neutral-800">{{ formatINR($q->tax_amount) }}</span>
                        </div>
                        <div class="p-3 rounded-2xl bg-[#091315] text-white border border-neutral-800">
                            <span class="text-[10px] font-bold uppercase text-[#D7FF53] font-mono block">Grand Total</span>
                            <span class="font-mono font-black text-sm text-white">{{ formatINR($q->total_amount) }}</span>
                        </div>
                    </div>
                </div>

                <!-- Quoted Line Items Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2.5">
                    @foreach($q->items as $it)
                        <div class="p-3 rounded-2xl bg-[#F5F6F8]/80 border border-neutral-200/70 flex items-center justify-between gap-3 text-xs">
                            <div class="min-w-0">
                                <span class="font-bold text-neutral-900 block truncate">{{ $it->product?->product_name ?? 'Product Cut' }}</span>
                                <span class="text-[10px] text-neutral-500 font-mono block">{{ number_format($it->quantity) }} {{ $it->uom ?? 'KG' }} @ ₹{{ number_format($it->rate, 2) }}</span>
                            </div>
                            <span class="font-mono font-black text-neutral-900 shrink-0">{{ formatINR($it->amount) }}</span>
                        </div>
                    @endforeach
                </div>

                <!-- Footer: Terms & Actions -->
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-3 border-t border-neutral-100 text-xs">
                    <div class="text-neutral-500 space-y-0.5">
                        <div><b class="text-neutral-700">Payment:</b> {{ $q->payment_terms ?: 'Standard' }}</div>
                        <div><b class="text-neutral-700">Freight:</b> {{ $q->freight_terms ?: 'Ex-Factory' }}</div>
                    </div>

                    <div class="flex items-center gap-2 flex-wrap">
                        <a href="{{ route('quotations.show', $q) }}" class="px-3.5 py-1.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-200 border border-neutral-200/80 transition-colors">
                            👁️ View / Print
                        </a>

                        @can('update', $q)
                            <button
                                type="button"
                                @click="openEditModal(@js($quotePayload))"
                                class="px-3.5 py-1.5 rounded-full text-xs font-bold text-neutral-800 bg-white hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-colors cursor-pointer"
                            >
                                ✏️ Edit
                            </button>
                        @endcan

                        @if($q->status !== 'ACCEPTED')
                            @can('convert', $q)
                                @if($q->customer_id)
                                    <form action="{{ route('quotations.convert', $q) }}" method="POST" x-data="vertixFormSubmit()" @submit="if (!confirm('Convert Quotation {{ $q->quotation_number }} to a live Sales Order?')) { $event.preventDefault(); return false; } return onSubmit($event);">
                                        @csrf
                                        <button type="submit" :disabled="isSubmitting" class="px-4 py-1.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs cursor-pointer disabled:opacity-50">
                                            ⚡ Convert to Order
                                        </button>
                                    </form>
                                @else
                                    <button
                                        type="button"
                                        @click="openConvertModal(@js($quotePayload))"
                                        class="px-4 py-1.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs cursor-pointer"
                                    >
                                        ⚡ Convert to Order
                                    </button>
                                @endif
                            @endcan
                        @endif

                        @can('delete', $q)
                            <form action="{{ route('quotations.destroy', $q) }}" method="POST" x-data="vertixFormSubmit()" @submit="if (!confirm('Delete Quotation {{ $q->quotation_number }}?')) { $event.preventDefault(); return false; } return onSubmit($event);">
                                @csrf
                                <button type="submit" :disabled="isSubmitting" class="p-1.5 rounded-full text-rose-600 bg-white hover:bg-rose-50 border border-rose-200 text-xs font-bold cursor-pointer disabled:opacity-50" title="Delete Quotation">
                                    🗑️
                                </button>
                            </form>
                        @endcan
                    </div>
                </div>
            </div>
        @empty
            <div class="bg-white rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
                <x-empty-state
                    icon="📄"
                    title="No Quotations Found"
                    description="Create a commercial quotation with real GST rates, validity windows, and packaging specs."
                    actionText="Create First Quotation"
                    actionClick="openNewModal()"
                />
            </div>
        @endforelse
    </div>

    <x-pagination :paginator="$quotations" label="quotations" />

    <!-- Create Quotation Modal -->
    <template x-teleport="body">
        <div x-show="isNewQuoteOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewQuoteOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-3xl overflow-hidden max-h-[92vh] flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            📄
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Create Commercial Quotation</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Formal Proforma & Pricing Commitment</p>
                        </div>
                    </div>
                    <button type="button" @click="isNewQuoteOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors p-1">✕</button>
                </div>
                <form action="{{ route('quotations.store') }}" method="POST" class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1 touch-scroll" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/70">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Link Customer Account (Optional)</label>
                            <select name="customer_id" x-model="newForm.customer_public_id" @change="onCustomerSelect($event)" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315]">
                                <option value="">-- Prospect / Unlinked --</option>
                                @foreach($customers as $c)
                                    <option value="{{ $c->public_id }}"
                                            data-company="{{ $c->company_name }}"
                                            data-contact="{{ $c->primary_contact_person }}"
                                            data-phone="{{ $c->primary_phone }}"
                                            data-email="{{ $c->primary_email }}">
                                        {{ $c->company_name }} ({{ $c->customer_code }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Link CRM Lead (Optional)</label>
                            <select name="lead_id" x-model="newForm.lead_public_id" @change="onLeadSelect($event)" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315]">
                                <option value="">-- None --</option>
                                @foreach($leads as $l)
                                    <option value="{{ $l->public_id }}"
                                            data-company="{{ $l->company_name }}"
                                            data-contact="{{ $l->contact_person }}"
                                            data-phone="{{ $l->phone }}"
                                            data-email="{{ $l->email }}">
                                        {{ $l->company_name }} ({{ $l->stage }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Company / Recipient Name *</label>
                            <input type="text" name="recipient_company" x-model="newForm.recipient_company" placeholder="e.g. Gimi Michi Food Ingredients" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Attention Person</label>
                            <input type="text" name="recipient_name" x-model="newForm.recipient_name" placeholder="e.g. Supriya Shah" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone / WhatsApp</label>
                            <input type="text" name="recipient_phone" x-model="newForm.recipient_phone" placeholder="+91 98250..." class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email Address</label>
                            <input type="email" name="recipient_email" x-model="newForm.recipient_email" placeholder="buyer@company.com" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Validity (Days) *</label>
                            <input type="number" min="1" max="365" name="validity_days" x-model.number="newForm.validity_days" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono font-bold focus:ring-2 focus:ring-[#091315]" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GST Rate Override</label>
                            <select name="gst_rate" x-model="newForm.gst_rate" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold focus:ring-2 focus:ring-[#091315]">
                                <option value="">Product Default GST</option>
                                <option value="0">0% (Exempt / Export)</option>
                                <option value="5">5% (Standard)</option>
                                <option value="12">12%</option>
                                <option value="18">18%</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Delivery Timeline</label>
                            <input type="text" name="delivery_timeline" x-model="newForm.delivery_timeline" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315]">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Payment Terms</label>
                            <input type="text" name="payment_terms" x-model="newForm.payment_terms" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315]">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight / Delivery Terms</label>
                            <input type="text" name="freight_terms" x-model="newForm.freight_terms" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315]">
                        </div>
                    </div>

                    <!-- Product Line Items Repeater -->
                    <div class="space-y-3 pt-1">
                        <div class="flex items-center justify-between">
                            <span class="font-black text-neutral-900 text-xs">Quoted Line Items</span>
                            <button type="button" @click="addNewItem()" class="px-3 py-1.5 rounded-full text-xs font-bold bg-[#F5F6F8] hover:bg-neutral-200 text-neutral-800 border border-neutral-200 cursor-pointer">
                                + Add Line Item
                            </button>
                        </div>

                        <template x-for="(item, idx) in newForm.items" :key="idx">
                            <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-2.5 relative">
                                <button type="button" x-show="newForm.items.length > 1" @click="removeNewItem(idx)" class="absolute top-2.5 right-2.5 text-neutral-400 hover:text-rose-600 font-bold cursor-pointer">✕</button>
                                <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pr-4">
                                    <div class="sm:col-span-5">
                                        <label class="block font-bold text-neutral-700 mb-1 text-[11px]">Product *</label>
                                        <select :name="'items[' + idx + '][product_id]'" x-model="item.product_public_id" @change="onNewItemProductChange(item, $event)" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315]" required>
                                            @foreach($products as $p)
                                                <option value="{{ $p->public_id }}" data-rate="{{ $p->standard_rate }}" data-gst="{{ $p->tax_rate_percent !== null ? (float) $p->tax_rate_percent : 5 }}" data-packaging="{{ $p->packaging }}">{{ $p->product_name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="sm:col-span-2">
                                        <label class="block font-bold text-neutral-700 mb-1 text-[11px]">Qty (KG) *</label>
                                        <input type="number" step="0.01" min="0.01" :name="'items[' + idx + '][quantity]'" x-model.number="item.quantity" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl font-mono text-right font-bold" required>
                                    </div>
                                    <div class="sm:col-span-2">
                                        <label class="block font-bold text-neutral-700 mb-1 text-[11px]">Rate (₹) *</label>
                                        <input type="number" step="0.01" min="0.01" :name="'items[' + idx + '][rate]'" x-model.number="item.rate" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl font-mono text-right font-bold" required>
                                    </div>
                                    <div class="sm:col-span-3">
                                        <label class="block font-bold text-neutral-700 mb-1 text-[11px]">Packaging</label>
                                        <input type="text" :name="'items[' + idx + '][packaging]'" x-model="item.packaging" placeholder="25 KG HDPE Bag" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl text-xs">
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <!-- Live Summary -->
                    <div class="p-4 bg-[#091315] text-white rounded-2xl space-y-1.5 text-xs">
                        <div class="flex items-center justify-between text-neutral-300">
                            <span>Subtotal:</span>
                            <span class="font-mono font-bold" x-text="'₹' + calcSubtotal(newForm.items).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})"></span>
                        </div>
                        <div class="flex items-center justify-between text-neutral-300">
                            <span>Estimated GST:</span>
                            <span class="font-mono font-bold" x-text="'₹' + calcTax(newForm.items, newForm.gst_rate).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})"></span>
                        </div>
                        <div class="flex items-center justify-between pt-2 border-t border-neutral-800 text-[#D7FF53] font-black text-sm">
                            <span>Total Quotation Value:</span>
                            <span class="font-mono" x-text="'₹' + (calcSubtotal(newForm.items) + calcTax(newForm.items, newForm.gst_rate)).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})"></span>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isNewQuoteOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer disabled:opacity-60 inline-flex items-center gap-1.5">
                            <span x-show="isSubmitting" class="vertix-submit-spinner"></span>
                            <span x-text="isSubmitting ? 'Generating...' : 'Generate Quotation'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Edit Quotation Modal -->
    <template x-teleport="body">
        <div x-show="isEditQuoteOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isEditQuoteOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-3xl overflow-hidden max-h-[92vh] flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div>
                        <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Edit Quotation</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono" x-text="editForm.quotation_number"></p>
                    </div>
                    <button type="button" @click="isEditQuoteOpen = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>
                <form :action="'/quotations/' + editForm.public_id + '/update'" method="POST" class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1 touch-scroll" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Linked Customer Account</label>
                            <select name="customer_id" x-model="editForm.customer_public_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="">-- Unlinked / Prospect --</option>
                                @foreach($customers as $c)
                                    <option value="{{ $c->public_id }}">{{ $c->company_name }} ({{ $c->customer_code }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Status</label>
                            <select name="status" x-model="editForm.status" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="DRAFT">DRAFT</option>
                                <option value="SENT">SENT</option>
                                <option value="ACCEPTED">ACCEPTED</option>
                                <option value="REJECTED">REJECTED</option>
                                <option value="EXPIRED">EXPIRED</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Recipient Company *</label>
                            <input type="text" name="recipient_company" x-model="editForm.recipient_company" class="w-full px-3 py-2 border border-neutral-200 rounded-xl" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Attention Person</label>
                            <input type="text" name="recipient_name" x-model="editForm.recipient_name" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone</label>
                            <input type="text" name="recipient_phone" x-model="editForm.recipient_phone" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="recipient_email" x-model="editForm.recipient_email" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Validity (Days)</label>
                            <input type="number" min="1" max="365" name="validity_days" x-model.number="editForm.validity_days" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GST Rate (%)</label>
                            <select name="gst_rate" x-model="editForm.gst_rate" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="0">0% (Exempt / Export)</option>
                                <option value="5">5% (Standard)</option>
                                <option value="12">12%</option>
                                <option value="18">18%</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Delivery Timeline</label>
                            <input type="text" name="delivery_timeline" x-model="editForm.delivery_timeline" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Payment Terms</label>
                            <input type="text" name="payment_terms" x-model="editForm.payment_terms" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight Terms</label>
                            <input type="text" name="freight_terms" x-model="editForm.freight_terms" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="space-y-2.5">
                        <div class="flex items-center justify-between">
                            <span class="font-black text-neutral-900">Line Items</span>
                            <button type="button" @click="addEditItem()" class="px-3 py-1 rounded-full text-xs font-bold bg-[#F5F6F8] hover:bg-neutral-200 border border-neutral-200 cursor-pointer">+ Add Line</button>
                        </div>
                        <template x-for="(item, idx) in editForm.items" :key="idx">
                            <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 relative">
                                <button type="button" x-show="editForm.items.length > 1" @click="removeEditItem(idx)" class="absolute top-2 right-2 text-neutral-400 hover:text-rose-600 font-bold cursor-pointer">✕</button>
                                <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 pr-4">
                                    <div class="sm:col-span-5">
                                        <select :name="'items[' + idx + '][product_id]'" x-model="item.product_public_id" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl" required>
                                            @foreach($products as $p)
                                                <option value="{{ $p->public_id }}">{{ $p->product_name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="sm:col-span-2">
                                        <input type="number" step="0.01" min="0.01" :name="'items[' + idx + '][quantity]'" x-model.number="item.quantity" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl font-mono text-right font-bold" required>
                                    </div>
                                    <div class="sm:col-span-2">
                                        <input type="number" step="0.01" min="0.01" :name="'items[' + idx + '][rate]'" x-model.number="item.rate" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl font-mono text-right font-bold" required>
                                    </div>
                                    <div class="sm:col-span-3">
                                        <input type="text" :name="'items[' + idx + '][packaging]'" x-model="item.packaging" placeholder="Packaging" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl">
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isEditQuoteOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer disabled:opacity-60 inline-flex items-center gap-1.5">
                            <span x-show="isSubmitting" class="vertix-submit-spinner"></span>
                            <span x-text="isSubmitting ? 'Saving...' : 'Save Quotation'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Convert to Order Modal (when quotation is not yet linked to a Customer) -->
    <template x-teleport="body">
        <div x-show="isConvertQuoteOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isConvertQuoteOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-md overflow-hidden">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between">
                    <div>
                        <h3 class="font-extrabold text-sm font-display">Convert Quotation to Sales Order</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono" x-text="convertForm.quotation_number"></p>
                    </div>
                    <button type="button" @click="isConvertQuoteOpen = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>
                <form :action="'/quotations/' + convertForm.public_id + '/convert'" method="POST" class="p-5 space-y-4 text-xs" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Select Customer Account *</label>
                        <select name="customer_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-medium" required>
                            <option value="">-- Choose Customer --</option>
                            @foreach($customers as $c)
                                <option value="{{ $c->public_id }}">{{ $c->company_name }} ({{ $c->customer_code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="pt-2 flex justify-end gap-2">
                        <button type="button" @click="isConvertQuoteOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full border border-[#c8f043] cursor-pointer disabled:opacity-60">
                            ⚡ Convert to Sales Order
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function quotationsPageApp() {
        const firstProductPublicId = '{{ $products->first()?->public_id ?? "" }}';
        const firstProductRate = {{ $products->first()?->standard_rate ?? 120 }};
        const firstProductGst = {{ $products->first()?->tax_rate_percent !== null ? (float) $products->first()->tax_rate_percent : 5 }};
        const firstProductPackaging = @js($products->first()?->packaging ?? '25 KG HDPE Bag with Poly Liner');

        return {
            isNewQuoteOpen: {{ $errors->any() ? 'true' : 'false' }},
            isEditQuoteOpen: false,
            isConvertQuoteOpen: false,
            newForm: {
                customer_public_id: '',
                lead_public_id: '',
                recipient_company: '',
                recipient_name: '',
                recipient_phone: '',
                recipient_email: '',
                validity_days: 14,
                gst_rate: '',
                payment_terms: '30 Days Credit',
                freight_terms: 'FOR Destination (Road Transport)',
                delivery_timeline: '7 to 10 days from PO confirmation',
                items: [
                    { product_public_id: firstProductPublicId, quantity: 5000, rate: firstProductRate, gst_rate: firstProductGst, packaging: firstProductPackaging }
                ]
            },
            editForm: {
                public_id: '',
                quotation_number: '',
                customer_public_id: '',
                recipient_company: '',
                recipient_name: '',
                recipient_phone: '',
                recipient_email: '',
                validity_days: 14,
                gst_rate: '5',
                payment_terms: '',
                freight_terms: '',
                delivery_timeline: '',
                status: 'SENT',
                items: []
            },
            convertForm: {
                public_id: '',
                quotation_number: ''
            },

            openNewModal() {
                this.isNewQuoteOpen = true;
            },

            openEditModal(quote) {
                const resolvedGst = (quote.gst_rate !== null && quote.gst_rate !== undefined && quote.gst_rate !== '') ? String(Number(quote.gst_rate)) : '5';
                this.editForm = {
                    ...quote,
                    gst_rate: resolvedGst,
                    items: (quote.items && quote.items.length > 0)
                        ? quote.items.map(it => ({ ...it }))
                        : [{ product_public_id: firstProductPublicId, quantity: 1000, rate: firstProductRate, packaging: firstProductPackaging }]
                };
                this.isEditQuoteOpen = true;
            },

            openConvertModal(quote) {
                this.convertForm = {
                    public_id: quote.public_id,
                    quotation_number: quote.quotation_number
                };
                this.isConvertQuoteOpen = true;
            },

            onCustomerSelect(e) {
                const opt = e.target.selectedOptions[0];
                if (opt && opt.value) {
                    this.newForm.recipient_company = opt.getAttribute('data-company') || '';
                    this.newForm.recipient_name = opt.getAttribute('data-contact') || '';
                    this.newForm.recipient_phone = opt.getAttribute('data-phone') || '';
                    this.newForm.recipient_email = opt.getAttribute('data-email') || '';
                }
            },

            onLeadSelect(e) {
                const opt = e.target.selectedOptions[0];
                if (opt && opt.value) {
                    this.newForm.recipient_company = opt.getAttribute('data-company') || this.newForm.recipient_company;
                    this.newForm.recipient_name = opt.getAttribute('data-contact') || this.newForm.recipient_name;
                    this.newForm.recipient_phone = opt.getAttribute('data-phone') || this.newForm.recipient_phone;
                    this.newForm.recipient_email = opt.getAttribute('data-email') || this.newForm.recipient_email;
                }
            },

            addNewItem() {
                this.newForm.items.push({
                    product_public_id: firstProductPublicId,
                    quantity: 1000,
                    rate: firstProductRate,
                    gst_rate: firstProductGst,
                    packaging: firstProductPackaging
                });
            },

            removeNewItem(idx) {
                if (this.newForm.items.length > 1) {
                    this.newForm.items.splice(idx, 1);
                }
            },

            addEditItem() {
                this.editForm.items.push({
                    product_public_id: firstProductPublicId,
                    quantity: 1000,
                    rate: firstProductRate,
                    packaging: firstProductPackaging
                });
            },

            removeEditItem(idx) {
                if (this.editForm.items.length > 1) {
                    this.editForm.items.splice(idx, 1);
                }
            },

            onNewItemProductChange(item, e) {
                const opt = e.target.selectedOptions[0];
                if (opt) {
                    const rate = opt.getAttribute('data-rate');
                    const gst = opt.getAttribute('data-gst');
                    const pkg = opt.getAttribute('data-packaging');
                    if (rate !== null && rate !== '') item.rate = parseFloat(rate);
                    if (gst !== null && gst !== '') item.gst_rate = parseFloat(gst);
                    if (pkg) item.packaging = pkg;
                }
            },

            calcSubtotal(items) {
                return (items || []).reduce((s, it) => s + ((parseFloat(it.quantity) || 0) * (parseFloat(it.rate) || 0)), 0);
            },

            calcTax(items, overrideRate) {
                const hasOverride = overrideRate !== '' && overrideRate !== null && overrideRate !== undefined;
                const explicitRate = hasOverride ? parseFloat(overrideRate) : null;
                return (items || []).reduce((s, it) => {
                    const amt = (parseFloat(it.quantity) || 0) * (parseFloat(it.rate) || 0);
                    const r = hasOverride ? explicitRate : (it.gst_rate !== undefined && it.gst_rate !== null ? parseFloat(it.gst_rate) : 5);
                    return s + (amt * (r / 100));
                }, 0);
            }
        }
    }
</script>
@endsection
