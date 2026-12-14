@extends('layouts.app')

@section('title', 'Quotations & Estimates')

@section('content')
<div class="space-y-6" x-data="quotationsPageApp()">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-xs">
        <div>
            <h2 class="text-xl font-black text-neutral-900">Quotation Generator & History</h2>
            <p class="text-xs text-neutral-500 mt-1">
                Create formal commercial price quotations with packaging specs, GST rates, freight terms, and WhatsApp sharing.
            </p>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <form method="GET" action="{{ route('quotations.index') }}" class="flex items-center gap-2">
                <input type="text" name="q" value="{{ $search ?? '' }}" placeholder="Search Quote #, client..."
                    class="px-3 py-1.5 text-xs border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] w-44">
            </form>
            <button
                @click="isNewQuoteOpen = true"
                class="flex items-center gap-1.5 px-4 py-2 rounded-full text-xs font-bold text-[#D7FF53] bg-[#091315] hover:bg-black shadow-2xs border border-neutral-800 transition-colors cursor-pointer shrink-0"
            >
                + Create New Quotation
            </button>
        </div>
    </div>

    <!-- Quotations Table -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs border-collapse">
                <thead>
                    <tr class="bg-slate-100 text-slate-700 border-b border-slate-200">
                        <th class="p-3.5 font-bold">Quote No</th>
                        <th class="p-3.5 font-bold">Date</th>
                        <th class="p-3.5 font-bold">Recipient / Client</th>
                        <th class="p-3.5 font-bold">Items Quoted</th>
                        <th class="p-3.5 font-bold">Payment & Freight Terms</th>
                        <th class="p-3.5 font-bold text-right">Total Amount (Inc GST)</th>
                        <th class="p-3.5 font-bold text-center">Status</th>
                        <th class="p-3.5 font-bold text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($quotations as $q)
                        <tr class="hover:bg-amber-50/40 transition-colors">
                            <td class="p-3.5 font-mono font-bold text-slate-900">{{ $q->quotation_number }}</td>
                            <td class="p-3.5 text-slate-600">{{ $q->quotation_date->format('d M Y') }}</td>
                            <td class="p-3.5">
                                <span class="font-bold text-slate-900 block">{{ $q->recipient_company }}</span>
                                <span class="text-[11px] text-slate-500">Attn: {{ $q->recipient_name ?? 'Purchase Head' }}</span>
                            </td>
                            <td class="p-3.5">
                                @foreach($q->items as $it)
                                    <div class="font-medium text-slate-800">{{ $it->product->product_name ?? 'Dehydrated cut' }}: <b>{{ number_format($it->quantity) }} kg @ ₹{{ $it->rate }}</b></div>
                                @endforeach
                            </td>
                            <td class="p-3.5 text-slate-600">
                                <div>{{ $q->payment_terms }}</div>
                                <div class="text-[11px] text-slate-500">{{ $q->freight_terms }}</div>
                            </td>
                            <td class="p-3.5 text-right font-black text-slate-900 text-sm">
                                {{ formatINR($q->total_amount) }}
                            </td>
                            <td class="p-3.5 text-center">
                                <span class="text-[10px] font-bold px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 uppercase">{{ $q->status }}</span>
                            </td>
                            <td class="p-3.5 text-right flex items-center justify-end gap-2">
                                <a href="{{ route('quotations.show', $q->id) }}" class="px-3 py-1.5 rounded-lg text-xs font-bold text-[#091315] hover:bg-[#D7FF53] bg-[#F3FED4] border border-[#D7FF53] transition-colors">
                                    View / Print →
                                </a>
                                @if(! in_array(strtoupper((string) $q->status), ['ACCEPTED', 'CONVERTED'], true))
                                    @if($q->customer_id)
                                    <form action="{{ route('quotations.convert', $q->id) }}" method="POST">
                                        @csrf
                                        <button type="submit" onclick="return confirm('Convert this Quotation to a live Sales Order?')" class="px-3 py-1.5 rounded-lg text-xs font-bold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-xs cursor-pointer">
                                            Convert to Order
                                        </button>
                                    </form>
                                    @else
                                    <button type="button" @click="openConvertModal({{ $q->id }}, @js($q->quotation_number), @js($q->recipient_company))" class="px-3 py-1.5 rounded-lg text-xs font-bold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-xs cursor-pointer">
                                        Convert to Order
                                    </button>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if(method_exists($quotations, 'links'))
            <div class="p-4 border-t border-slate-200">
                {{ $quotations->links() }}
            </div>
        @endif
    </div>

    <!-- Create Quotation Modal -->
    <template x-teleport="body">
        <div x-show="isNewQuoteOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewQuoteOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-2xl overflow-hidden max-h-[92vh] flex flex-col">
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
                    <button @click="isNewQuoteOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors p-1">✕</button>
                </div>
                <form action="{{ route('quotations.store') }}" method="POST" class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1 touch-scroll">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Link Customer Account (Optional)</label>
                            <select name="customer_id" x-model="selectedCustomerId" @change="onCustomerSelect()" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="">— Prospect / Walk-in Client —</option>
                                @foreach($customers as $c)
                                    <option value="{{ $c->id }}">{{ $c->company_name }} ({{ $c->city }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Company / Client Name *</label>
                            <input type="text" name="recipient_company" x-model="recipientCompany" placeholder="e.g. Gimi Michi Food Ingredients" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Attention Person</label>
                            <input type="text" name="recipient_name" x-model="recipientName" placeholder="e.g. Supriya Shah" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone / WhatsApp</label>
                            <input type="text" name="recipient_phone" x-model="recipientPhone" placeholder="e.g. +91 98250..." class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="recipient_email" x-model="recipientEmail" placeholder="buyer@company.com" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Payment Terms</label>
                            <input type="text" name="payment_terms" value="30 Days Credit" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight / Delivery Terms</label>
                            <input type="text" name="freight_terms" value="FOR Destination (Freight Carrier Road Transport)" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GST Rate (%)</label>
                            <select name="tax_rate" x-model.number="taxRate" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="0">0% (Zero-Rated / Exempt)</option>
                                <option value="5">5% (Standard Agro GST)</option>
                                <option value="12">12% GST</option>
                                <option value="18">18% GST</option>
                            </select>
                        </div>
                    </div>

                    <!-- Product Line Items -->
                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-neutral-800">Quoted Line Items</span>
                            <button type="button" @click="addQuoteItem()" class="px-3 py-1 rounded-lg text-[11px] font-bold bg-[#091315] text-[#D7FF53] hover:bg-black cursor-pointer">
                                + Add Line Item
                            </button>
                        </div>

                        <template x-for="(item, idx) in quoteItems" :key="idx">
                            <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-2.5">
                                <div class="flex items-center justify-between">
                                    <span class="font-bold text-neutral-700" x-text="'Line Item #' + (idx + 1)"></span>
                                    <button type="button" x-show="quoteItems.length > 1" @click="removeQuoteItem(idx)" class="text-rose-600 hover:text-rose-800 font-bold text-[11px] cursor-pointer">
                                        Remove
                                    </button>
                                </div>
                                <div class="grid grid-cols-1 sm:grid-cols-4 gap-2.5">
                                    <div class="sm:col-span-2">
                                        <label class="block font-bold text-neutral-700 mb-1">Product</label>
                                        <select :name="'items[' + idx + '][product_id]'" x-model="item.product_id" @change="onProductSelect(idx)" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                                            @foreach($products as $p)
                                                <option value="{{ $p->id }}">{{ $p->product_name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block font-bold text-neutral-700 mb-1">Quantity (KG)</label>
                                        <input type="number" step="0.01" min="0.01" :name="'items[' + idx + '][quantity]'" x-model.number="item.quantity" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                                    </div>
                                    <div>
                                        <label class="block font-bold text-neutral-700 mb-1">Rate / KG (₹)</label>
                                        <input type="number" step="0.01" min="0.01" :name="'items[' + idx + '][rate]'" x-model.number="item.rate" class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                                    </div>
                                </div>
                                <div>
                                    <label class="block font-bold text-neutral-700 mb-1">Packaging Spec</label>
                                    <input type="text" :name="'items[' + idx + '][packaging]'" x-model="item.packaging" placeholder="25 KG HDPE Bag with Poly Liner" class="w-full px-2.5 py-1.5 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                </div>
                            </div>
                        </template>

                        <div class="p-3 bg-slate-50 rounded-xl border border-slate-200 flex items-center justify-between font-mono text-[11px]">
                            <span>Subtotal: <b x-text="'₹' + quoteSubtotal().toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})"></b></span>
                            <span>GST (<span x-text="taxRate"></span>%): <b x-text="'₹' + quoteTax().toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})"></b></span>
                            <span class="text-slate-900 font-black">Grand Total: <span x-text="'₹' + quoteTotal().toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2})"></span></span>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isNewQuoteOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer">Generate Quotation</button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Convert Quotation to Sales Order Modal (when customer is not linked yet) -->
    <template x-teleport="body">
        <div x-show="isConvertModalOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isConvertModalOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-md overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div>
                        <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Convert Quotation to Sales Order</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono" x-text="convertQuoteNumber + ' · ' + convertRecipientCompany"></p>
                    </div>
                    <button @click="isConvertModalOpen = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>
                <form :action="'/quotations/' + convertQuoteId + '/convert'" method="POST" class="p-4 sm:p-5 space-y-4 text-xs">
                    @csrf
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Select Customer Account *</label>
                        <select name="customer_id" required class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                            <option value="">— Choose Customer Account —</option>
                            @foreach($customers as $c)
                                <option value="{{ $c->id }}">{{ $c->company_name }} ({{ $c->city }})</option>
                            @endforeach
                        </select>
                        <p class="text-[11px] text-neutral-500 mt-1">Required to bind Sales Order & GST ledger to an active customer.</p>
                    </div>
                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isConvertModalOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full border border-[#c8f043] cursor-pointer">Confirm Conversion</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function quotationsPageApp() {
        const customersMap = @json($customers->keyBy('id'));
        const productsList = @json($products);
        const firstProduct = productsList.length > 0 ? productsList[0] : null;

        return {
            isNewQuoteOpen: false,
            isConvertModalOpen: false,
            convertQuoteId: null,
            convertQuoteNumber: '',
            convertRecipientCompany: '',
            selectedCustomerId: '',
            recipientCompany: '',
            recipientName: '',
            recipientPhone: '',
            recipientEmail: '',
            taxRate: 5,
            quoteItems: [{
                product_id: firstProduct ? firstProduct.id : '',
                quantity: 5000,
                rate: firstProduct ? parseFloat(firstProduct.standard_rate || 115) : 115,
                packaging: firstProduct ? (firstProduct.packaging || '25 KG HDPE Bag with Poly Liner') : '25 KG HDPE Bag with Poly Liner',
            }],
            onCustomerSelect() {
                const c = customersMap[this.selectedCustomerId];
                if (c) {
                    this.recipientCompany = c.company_name || '';
                    this.recipientName = c.primary_contact_person || '';
                    this.recipientPhone = c.primary_phone || '';
                    this.recipientEmail = c.primary_email || '';
                }
            },
            onProductSelect(idx) {
                const pid = this.quoteItems[idx].product_id;
                const prod = productsList.find(p => String(p.id) === String(pid));
                if (prod) {
                    this.quoteItems[idx].rate = parseFloat(prod.standard_rate || 0);
                    this.quoteItems[idx].packaging = prod.packaging || '25 KG HDPE Bag with Poly Liner';
                }
            },
            addQuoteItem() {
                this.quoteItems.push({
                    product_id: firstProduct ? firstProduct.id : '',
                    quantity: 1000,
                    rate: firstProduct ? parseFloat(firstProduct.standard_rate || 115) : 115,
                    packaging: firstProduct ? (firstProduct.packaging || '25 KG HDPE Bag with Poly Liner') : '25 KG HDPE Bag with Poly Liner',
                });
            },
            removeQuoteItem(idx) {
                if (this.quoteItems.length > 1) {
                    this.quoteItems.splice(idx, 1);
                }
            },
            quoteSubtotal() {
                return this.quoteItems.reduce((sum, it) => sum + ((parseFloat(it.quantity) || 0) * (parseFloat(it.rate) || 0)), 0);
            },
            quoteTax() {
                return this.quoteSubtotal() * ((parseFloat(this.taxRate) || 0) / 100);
            },
            quoteTotal() {
                return this.quoteSubtotal() + this.quoteTax();
            },
            openConvertModal(id, number, company) {
                this.convertQuoteId = id;
                this.convertQuoteNumber = number;
                this.convertRecipientCompany = company || '';
                this.isConvertModalOpen = true;
            }
        }
    }
</script>
@endsection
