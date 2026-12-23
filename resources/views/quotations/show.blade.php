@extends('layouts.app')

@section('title', 'Quotation — ' . ($quotation->quotation_number ?? 'Details'))

@section('content')
@php
    $gstRateValue = $quotation->gst_rate !== null
        ? (float) $quotation->gst_rate
        : ($quotation->tax_rate !== null
            ? (float) $quotation->tax_rate
            : ((float) $quotation->subtotal > 0 ? round(((float) $quotation->tax_amount / (float) $quotation->subtotal) * 100, 2) : 5.0));
    $validityDays = ($quotation->quotation_date && $quotation->valid_until)
        ? max(1, (int) $quotation->quotation_date->diffInDays($quotation->valid_until))
        : 14;
    $quoteEditPayload = [
        'public_id' => $quotation->public_id,
        'quotation_number' => $quotation->quotation_number,
        'customer_public_id' => $quotation->customer?->public_id ?? '',
        'recipient_company' => $quotation->recipient_company,
        'recipient_name' => $quotation->recipient_name ?? '',
        'recipient_phone' => $quotation->recipient_phone ?? '',
        'recipient_email' => $quotation->recipient_email ?? '',
        'validity_days' => $validityDays,
        'gst_rate' => (string) ((float) $gstRateValue),
        'payment_terms' => $quotation->payment_terms ?? '',
        'freight_terms' => $quotation->freight_terms ?? '',
        'delivery_timeline' => $quotation->delivery_timeline ?? '',
        'status' => $quotation->status,
        'notes' => $quotation->notes ?? '',
    ];
@endphp

<div class="space-y-6 max-w-4xl mx-auto pb-12" x-data="{ isEditOpen: false, isConvertOpen: false, form: @js($quoteEditPayload) }">
    <!-- Breadcrumb & Header Actions -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 print:hidden">
        <a href="{{ route('quotations.index') }}" class="text-xs font-bold text-slate-500 hover:text-slate-900 flex items-center gap-1">
            ← Back to Quotations
        </a>
        <div class="flex items-center gap-2 flex-wrap">
            @can('update', $quotation)
                <button type="button" @click="isEditOpen = true" class="px-3.5 py-1.5 rounded-full text-xs font-bold text-neutral-800 bg-white hover:bg-neutral-100 border border-neutral-200 shadow-2xs cursor-pointer">
                    ✏️ Edit Quotation
                </button>
            @endcan

            @if($quotation->status !== 'ACCEPTED')
                @can('convert', $quotation)
                    @if($quotation->customer_id)
                        <form action="{{ route('quotations.convert', $quotation) }}" method="POST" class="inline" x-data="vertixFormSubmit()" @submit="if (!confirm('Convert this Quotation to a live Sales Order?')) { $event.preventDefault(); return false; } return onSubmit($event);">
                            @csrf
                            <button type="submit" :disabled="isSubmitting" class="px-3.5 py-1.5 rounded-full text-xs font-bold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-xs cursor-pointer disabled:opacity-50">
                                ⚡ Convert to Order
                            </button>
                        </form>
                    @else
                        <button type="button" @click="isConvertOpen = true" class="px-3.5 py-1.5 rounded-full text-xs font-bold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-xs cursor-pointer">
                            ⚡ Convert to Order
                        </button>
                    @endif
                @endcan
            @endif

            <button type="button" onclick="window.print()" class="px-3.5 py-1.5 rounded-full text-xs font-bold text-slate-700 bg-white hover:bg-slate-50 border border-slate-200 shadow-xs cursor-pointer">
                🖨️ Print / Save PDF
            </button>

            <a
                href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $quotation->recipient_phone ?: '') }}?text={{ urlencode('Hi ' . ($quotation->recipient_name ?: 'Sir') . ', please find attached formal quotation ' . $quotation->quotation_number . ' from ' . ($currentTenant->name ?? config('app.name', 'ERPSaaS')) . ' for total ' . formatINR($quotation->total_amount) . '. Looking forward to your purchase order confirmation.') }}"
                target="_blank"
                class="px-3.5 py-1.5 rounded-full text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 shadow-xs cursor-pointer"
            >
                💬 Share on WhatsApp
            </a>

            @can('delete', $quotation)
                <form action="{{ route('quotations.destroy', $quotation) }}" method="POST" class="inline" x-data="vertixFormSubmit()" @submit="if (!confirm('Delete Quotation {{ $quotation->quotation_number }}?')) { $event.preventDefault(); return false; } return onSubmit($event);">
                    @csrf
                    <button type="submit" :disabled="isSubmitting" class="px-3.5 py-1.5 rounded-full text-xs font-bold text-rose-700 bg-rose-50 hover:bg-rose-100 border border-rose-200 cursor-pointer disabled:opacity-50">
                        🗑️ Delete
                    </button>
                </form>
            @endcan
        </div>
    </div>

    <!-- Formal Printable Quotation Sheet -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-slate-200 p-4 sm:p-8 shadow-sm space-y-6 print:border-none print:shadow-none">
        <!-- Letterhead -->
        <div class="flex flex-col sm:flex-row items-start justify-between gap-4 border-b border-slate-200 pb-6">
            <div class="flex items-center gap-3">
                <div class="w-12 h-12 rounded-xl bg-slate-900 text-[#D7FF53] flex items-center justify-center font-black text-xl shrink-0">
                    {{ strtoupper(substr($currentTenant->name ?? 'CO', 0, 2)) }}
                </div>
                <div>
                    <h1 class="text-xl font-black text-slate-900">{{ strtoupper($currentTenant->name ?? config('app.name', 'COMPANY')) }}</h1>
                    <p class="text-xs text-slate-500">{{ $currentTenant->tagline ?: 'GST Billing & Operations' }}</p>
                    <p class="text-[11px] text-slate-400">{{ $currentTenant->full_address }} | {{ $currentTenant->email ?? 'contact@company.com' }}</p>
                    <p class="text-[10px] text-slate-500 font-mono">{{ $currentTenant->tax_id_label ?? 'GSTIN' }}: {{ $currentTenant->tax_id_number ?? 'N/A' }} {{ $currentTenant->iec_code ? ' | IEC: ' . $currentTenant->iec_code : '' }}</p>
                </div>
            </div>

            <div class="sm:text-right w-full sm:w-auto">
                <span class="text-xs font-bold text-amber-700 bg-amber-50 px-2.5 py-1 rounded-full uppercase border border-amber-200 inline-block sm:block mb-1">
                    Commercial Quotation · {{ $quotation->status }}
                </span>
                <p class="font-mono font-bold text-sm text-slate-900">{{ $quotation->quotation_number }}</p>
                <p class="text-xs text-slate-500">Date: {{ $quotation->quotation_date?->format('d M Y') ?? '—' }}</p>
                <p class="text-xs text-slate-500">Valid Until: {{ $quotation->valid_until?->format('d M Y') ?? '—' }}</p>
            </div>
        </div>

        <!-- Recipient Info -->
        <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <span class="text-[10px] uppercase font-bold text-slate-400 block mb-1">Quotation Issued To:</span>
                <p class="font-bold text-sm text-slate-900">{{ $quotation->recipient_company }}</p>
                <p class="text-slate-600">Attn: {{ $quotation->recipient_name ?? 'Purchase Head' }} ({{ $quotation->recipient_phone ?? 'Phone on file' }})</p>
                @if($quotation->recipient_email)
                    <p class="text-slate-600">{{ $quotation->recipient_email }}</p>
                @endif
            </div>
            @if($quotation->customer)
                <a href="{{ route('customers.show', $quotation->customer) }}" class="px-3 py-1.5 rounded-full bg-white border border-slate-200 text-xs font-bold text-slate-800 hover:bg-slate-100 print:hidden self-start sm:self-center">
                    👤 View Client Account →
                </a>
            @endif
        </div>

        <!-- Line Items Responsive Cards (Zero Tables) -->
        <div class="space-y-2.5">
            <h4 class="font-extrabold text-xs uppercase tracking-wider text-slate-500 font-mono">Quoted Products & Specifications</h4>
            <div class="space-y-2">
                @foreach($quotation->items as $idx => $it)
                    <div class="p-3.5 rounded-2xl border border-slate-200 bg-slate-50/70 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                        <div class="flex items-start gap-3">
                            <span class="w-6 h-6 rounded-lg bg-slate-900 text-[#D7FF53] font-mono font-bold text-[11px] flex items-center justify-center shrink-0">
                                {{ $idx + 1 }}
                            </span>
                            <div>
                                <span class="font-bold text-slate-900 block">{{ $it->product?->product_name ?? 'Product' }}</span>
                                <span class="text-[11px] text-slate-500 font-mono block">
                                    HSN: {{ $it->product?->hsn_code ?? '—' }}
                                    @if($it->packaging) · {{ $it->packaging }} @endif
                                </span>
                            </div>
                        </div>

                        <div class="grid grid-cols-3 gap-4 sm:text-right border-t sm:border-t-0 pt-2 sm:pt-0 border-slate-200">
                            <div>
                                <span class="text-[9px] uppercase font-bold text-slate-400 block font-mono">Quantity</span>
                                <span class="font-mono font-bold text-slate-900">{{ number_format($it->quantity) }} {{ $it->uom }}</span>
                            </div>
                            <div>
                                <span class="text-[9px] uppercase font-bold text-slate-400 block font-mono">Rate</span>
                                <span class="font-mono text-slate-700">₹{{ number_format($it->rate, 2) }}</span>
                            </div>
                            <div>
                                <span class="text-[9px] uppercase font-bold text-slate-400 block font-mono">Amount</span>
                                <span class="font-mono font-black text-slate-900">{{ formatINR($it->amount) }}</span>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- Totals & Calculations -->
        <div class="flex justify-end pt-2">
            <div class="w-full sm:w-80 space-y-1.5 text-xs text-right border-t border-slate-200 pt-3">
                <div class="flex justify-between text-slate-600">
                    <span>Subtotal:</span>
                    <span class="font-bold text-slate-900 font-mono">{{ formatINR($quotation->subtotal) }}</span>
                </div>
                <div class="flex justify-between text-slate-600">
                    <span>GST ({{ rtrim(rtrim(number_format($gstRateValue, 2), '0'), '.') }}%):</span>
                    <span class="font-bold text-slate-900 font-mono">{{ formatINR($quotation->tax_amount) }}</span>
                </div>
                <div class="flex justify-between text-base font-black text-slate-900 border-t border-slate-200 pt-2">
                    <span>Total Amount:</span>
                    <span class="text-emerald-700 font-mono">{{ formatINR($quotation->total_amount) }}</span>
                </div>
            </div>
        </div>

        <!-- Terms & Conditions -->
        <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 text-xs space-y-1.5">
            <h4 class="font-bold text-slate-800 uppercase tracking-wide mb-1">Commercial Terms & Conditions:</h4>
            <p class="text-slate-600">1. <b>Payment Terms:</b> {{ $quotation->payment_terms }}</p>
            <p class="text-slate-600">2. <b>Freight / Dispatch:</b> {{ $quotation->freight_terms }}</p>
            <p class="text-slate-600">3. <b>Delivery Schedule:</b> {{ $quotation->delivery_timeline }}</p>
            @if($quotation->notes)
                <p class="text-slate-600">4. <b>Notes:</b> {{ $quotation->notes }}</p>
            @endif
        </div>

        <!-- Signature -->
        <div class="flex items-center justify-between pt-6 border-t border-slate-200 text-xs text-slate-500">
            <div>
                <p class="font-bold text-slate-800">For {{ strtoupper($currentTenant->name ?? config('app.name', 'COMPANY')) }}</p>
                <p class="mt-6 text-slate-600 font-medium">Authorized Signatory</p>
            </div>
            <div class="text-right">
                <p class="font-bold text-slate-800">Prepared by: {{ $quotation->salesperson?->name ?? $currentUser?->name ?? 'Authorized Team' }}</p>
                <p class="text-[11px] text-slate-400">Operations & Sales</p>
            </div>
        </div>
    </div>

    <!-- Edit Modal -->
    <template x-teleport="body">
        <div x-show="isEditOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isEditOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-2xl overflow-hidden max-h-[92vh] flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div>
                        <h3 class="font-extrabold text-sm font-display">Edit Quotation</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono">{{ $quotation->quotation_number }}</p>
                    </div>
                    <button type="button" @click="isEditOpen = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>
                <form action="{{ route('quotations.update', $quotation) }}" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Customer Account</label>
                            <select name="customer_id" x-model="form.customer_public_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="">-- Unlinked / Prospect --</option>
                                @foreach($customers as $c)
                                    <option value="{{ $c->public_id }}">{{ $c->company_name }} ({{ $c->customer_code }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Status</label>
                            <select name="status" x-model="form.status" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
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
                            <input type="text" name="recipient_company" x-model="form.recipient_company" class="w-full px-3 py-2 border border-neutral-200 rounded-xl" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Attention Person</label>
                            <input type="text" name="recipient_name" x-model="form.recipient_name" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone</label>
                            <input type="text" name="recipient_phone" x-model="form.recipient_phone" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="recipient_email" x-model="form.recipient_email" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Validity (Days)</label>
                            <input type="number" min="1" max="365" name="validity_days" x-model.number="form.validity_days" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GST Rate (%)</label>
                            <select name="gst_rate" x-model="form.gst_rate" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="0">0% (Exempt / Export)</option>
                                <option value="5">5% (Standard)</option>
                                <option value="12">12%</option>
                                <option value="18">18%</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Delivery Timeline</label>
                            <input type="text" name="delivery_timeline" x-model="form.delivery_timeline" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Payment Terms</label>
                            <input type="text" name="payment_terms" x-model="form.payment_terms" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight Terms</label>
                            <input type="text" name="freight_terms" x-model="form.freight_terms" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Notes</label>
                        <textarea name="notes" x-model="form.notes" rows="2" class="w-full p-2.5 border border-neutral-200 rounded-xl"></textarea>
                    </div>
                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isEditOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full border border-[#c8f043] cursor-pointer disabled:opacity-60">
                            Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Convert Modal -->
    <template x-teleport="body">
        <div x-show="isConvertOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isConvertOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-md overflow-hidden">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between">
                    <div>
                        <h3 class="font-extrabold text-sm font-display">Convert Quotation to Sales Order</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono">{{ $quotation->quotation_number }}</p>
                    </div>
                    <button type="button" @click="isConvertOpen = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>
                <form action="{{ route('quotations.convert', $quotation) }}" method="POST" class="p-5 space-y-4 text-xs" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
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
                        <button type="button" @click="isConvertOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full border border-[#c8f043] cursor-pointer disabled:opacity-60">
                            ⚡ Convert to Sales Order
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>
@endsection
