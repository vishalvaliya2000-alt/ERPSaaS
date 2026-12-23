@extends('layouts.app')

@section('title', 'Customer 360 — ' . ($customer->company_name ?? 'Account Details'))

@section('content')
@php
    $health = getHealthBadge((string) ($customer->health_score ?? 'HEALTHY'));
    $totalInvoicedDisplay = $customer->invoices->isNotEmpty()
        ? (float) $customer->invoices->where('status', '!=', 'CANCELLED')->sum('total_amount')
        : (float) $customer->total_revenue;
    if ($totalInvoicedDisplay <= 0 && $customer->total_revenue > 0) {
        $totalInvoicedDisplay = (float) $customer->total_revenue;
    }
    $productSummary = $customer->product_fulfillment_summary;
    $distinctUoms = $productSummary->pluck('uom')->filter()->unique()->values();
    $aggUom = $distinctUoms->count() === 1 ? $distinctUoms->first() : 'KG';
    $stageLabel = match(strtoupper((string) ($customer->stage ?? 'ACTIVE'))) {
        'ACTIVE', 'REPEAT_CUSTOMER' => 'Active',
        'FIRST_ORDER' => 'First Order',
        'DORMANT' => 'Dormant',
        'LEAD', 'TRIAL', 'QUOTED', 'NEGOTIATION' => 'Lead',
        'CHURN_RISK' => 'Churn Risk',
        default => ucwords(strtolower(str_replace('_', ' ', (string) $customer->stage))),
    };
@endphp

<div class="space-y-6 pb-12" x-data="{
    tab: '{{ request()->has('range') || request()->has('from') ? 'overview' : 'overview' }}',
    whatsappOpen: false,
    isQuoteModalOpen: false,
    isSampleModalOpen: false,
    isEditCustomerOpen: false,
    isLogoModalOpen: false,
    isDocUploadOpen: false,
    msg: @js('Hi ' . ($customer->primary_contact_person ?: $customer->company_name) . ', following up regarding your open orders and upcoming requirements. Please let me know your schedule.')
}">
    <!-- Breadcrumb -->
    <div class="flex items-center justify-between gap-3 flex-wrap text-xs text-neutral-500 font-medium">
        <div class="flex items-center gap-2">
            <a href="{{ route('customers.index') }}" class="px-3 py-1 rounded-full bg-white hover:bg-neutral-100 text-neutral-700 font-bold border border-neutral-200/80 shadow-2xs transition-all flex items-center gap-1.5">
                <span>←</span>
                <span>Clients Directory</span>
            </a>
            <span class="text-neutral-300">/</span>
            <span class="text-neutral-900 font-bold font-display">{{ $customer->company_name }}</span>
        </div>

        <div class="flex items-center gap-2">
            @can('viewLedger', $customer)
                <a href="{{ route('customers.ledger', $customer) }}" class="px-3.5 py-1.5 rounded-full bg-[#091315] text-[#D7FF53] hover:bg-black font-bold text-xs shadow-2xs transition-all flex items-center gap-1.5">
                    <span>📒</span>
                    <span>View Financial Ledger</span>
                </a>
            @endcan
        </div>
    </div>

    <!-- Client 360 Header Card -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 lg:p-7 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-6">
            <div class="flex items-start gap-4">
                <!-- Client Logo or Initials + Upload Trigger -->
                <div class="relative shrink-0">
                    @if(!empty($customer->logo_path))
                        <div class="w-16 h-16 sm:w-20 sm:h-20 rounded-2xl bg-[#F5F6F8] border border-neutral-200/80 overflow-hidden flex items-center justify-center shadow-xs">
                            <img src="{{ route('customers.logo', $customer) }}" alt="{{ $customer->company_name }} logo" class="w-full h-full object-contain p-1.5">
                        </div>
                    @else
                        <div class="w-16 h-16 sm:w-20 sm:h-20 rounded-2xl bg-[#091315] text-[#D7FF53] font-black text-2xl flex items-center justify-center shadow-xs border border-neutral-800 font-display">
                            {{ strtoupper(substr($customer->company_name, 0, 2)) }}
                        </div>
                    @endif

                    @can('manageDocuments', $customer)
                        <button
                            type="button"
                            @click="isLogoModalOpen = true"
                            class="mt-1.5 w-full px-2 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] hover:bg-neutral-200 text-neutral-700 border border-neutral-200/80 transition-colors cursor-pointer block text-center"
                        >
                            {{ !empty($customer->logo_path) ? 'Change Logo' : '+ Add Logo' }}
                        </button>
                    @endcan
                </div>

                <div class="space-y-1.5">
                    <div class="flex items-center gap-2.5 flex-wrap">
                        <h1 class="text-2xl lg:text-3xl font-black text-neutral-900 font-display tracking-tight">{{ $customer->company_name }}</h1>
                        @if(!empty($customer->trade_name) && $customer->trade_name !== $customer->company_name)
                            <span class="text-sm font-semibold text-neutral-500 font-sans">({{ $customer->trade_name }})</span>
                        @endif
                        <span class="font-mono text-xs font-bold px-2.5 py-0.5 rounded-full bg-neutral-100 text-neutral-600 border border-neutral-200/80">
                            {{ $customer->customer_code }}
                        </span>
                        <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80 font-mono">
                            {{ $stageLabel }}
                        </span>
                        <span class="text-xs font-bold px-3 py-1 rounded-full border flex items-center gap-1.5 font-mono {{ $health['bg'] }}">
                            <span class="w-2 h-2 rounded-full {{ $health['dot'] }}"></span>
                            {{ $health['label'] }}
                        </span>
                    </div>
                    <p class="text-xs text-neutral-500 flex items-center gap-2.5 flex-wrap font-medium">
                        @if(!empty($customer->trade_name) && $customer->trade_name !== $customer->company_name)
                            <span>Trade Name: <b class="text-neutral-800">{{ $customer->trade_name }}</b></span>
                            <span class="text-neutral-300">·</span>
                        @endif
                        <span>GSTIN: <b class="font-mono text-neutral-800">{{ $customer->gst_number ?? 'Unregistered' }}</b></span>
                        <span class="text-neutral-300">·</span>
                        <span>📍 {{ $customer->city ? $customer->city . ', ' : '' }}{{ $customer->state ?? 'India' }}</span>
                        <span class="text-neutral-300">·</span>
                        <span>Terms: <b class="text-neutral-800">{{ $customer->payment_terms_days }} Days Credit</b></span>
                        @if($customer->salesperson)
                            <span class="text-neutral-300">·</span>
                            <span>Account Owner: <b class="text-neutral-800">{{ $customer->salesperson->name }}</b></span>
                        @endif
                    </p>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="flex items-center gap-2 flex-wrap">
                <button
                    type="button"
                    @click="msg = @js('Hi ' . ($customer->primary_contact_person ?: $customer->company_name) . ', following up regarding your open orders and upcoming requirements.'); whatsappOpen = true"
                    class="flex items-center gap-1.5 px-4 py-2.5 rounded-full text-xs font-bold text-emerald-900 bg-emerald-50 hover:bg-emerald-100 border border-emerald-200/80 shadow-2xs transition-all cursor-pointer"
                >
                    <span>💬</span>
                    <span>WhatsApp</span>
                </button>
                @if($customer->primary_phone)
                    <a
                        href="tel:{{ $customer->primary_phone }}"
                        class="flex items-center gap-1.5 px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all"
                    >
                        <span>📞</span>
                        <span>Call {{ $customer->primary_contact_person ? "({$customer->primary_contact_person})" : '' }}</span>
                    </a>
                @endif
                @can('update', $customer)
                    <button
                        type="button"
                        @click="isEditCustomerOpen = true"
                        class="flex items-center gap-1.5 px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all cursor-pointer"
                    >
                        <span>✏️</span>
                        <span>Edit Profile</span>
                    </button>
                @endcan
                @can('delete', $customer)
                    <form action="{{ route('customers.destroy', $customer) }}" method="POST" onsubmit="return confirm('Are you sure you want to delete {{ addslashes($customer->company_name) }}? This is only permitted if no financial or commercial dependencies exist.');">
                        @csrf
                        <button type="submit" class="px-3.5 py-2.5 rounded-full text-xs font-bold text-rose-700 bg-rose-50 hover:bg-rose-100 border border-rose-200/80 transition-all cursor-pointer">
                            🗑️ Delete
                        </button>
                    </form>
                @endcan
            </div>
        </div>

        <!-- Overview KPIs Grid (Sec 5.2) -->
        <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3 mt-6 pt-6 border-t border-neutral-100 text-center">
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold text-neutral-400 uppercase block font-mono">Total Revenue</span>
                <p class="text-sm sm:text-base font-black text-neutral-900 mt-1 font-display">{{ formatINR($totalInvoicedDisplay) }}</p>
            </div>
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold text-neutral-400 uppercase block font-mono">Outstanding</span>
                <p class="text-sm sm:text-base font-black mt-1 font-display {{ $netOutstanding > 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                    {{ formatINR($netOutstanding) }}
                </p>
            </div>
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold text-neutral-500 uppercase block font-mono">Total Orders</span>
                <p class="text-sm sm:text-base font-black text-neutral-900 mt-1 font-display">{{ $customer->salesOrders->count() }} POs</p>
            </div>
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold text-neutral-500 uppercase block font-mono">Confirmed Ordered</span>
                <p class="text-sm sm:text-base font-black text-neutral-900 mt-1 font-display">{{ number_format($customer->total_ordered_qty) }} <span class="text-[10px] font-normal text-neutral-400">{{ $aggUom }}</span></p>
            </div>
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold text-emerald-700 uppercase block font-mono">Supplied Qty</span>
                <p class="text-sm sm:text-base font-black text-emerald-600 mt-1 font-display">{{ number_format($customer->total_supplied_qty) }} <span class="text-[10px] font-normal text-emerald-500">{{ $aggUom }}</span></p>
            </div>
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold {{ $customer->total_pending_qty > 0 ? 'text-amber-800' : 'text-neutral-400' }} uppercase block font-mono">Pending Qty</span>
                <p class="text-sm sm:text-base font-black mt-1 font-display {{ $customer->total_pending_qty > 0 ? 'text-amber-600' : 'text-neutral-400' }}">
                    {{ number_format($customer->total_pending_qty) }} <span class="text-[10px] font-normal text-neutral-400">{{ $aggUom }}</span>
                </p>
            </div>
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold text-neutral-400 uppercase block font-mono">Last Order Date</span>
                <p class="text-sm sm:text-base font-black text-neutral-900 mt-1 font-display">{{ $customer->last_order_date ? $customer->last_order_date->format('d M Y') : ($customer->salesOrders->first()?->order_date?->format('d M Y') ?? '—') }}</p>
            </div>
            <div class="bg-[#F5F6F8] p-3 rounded-2xl border border-neutral-200/60">
                <span class="text-[10px] font-bold text-neutral-400 uppercase block font-mono">Last Invoice Date</span>
                <p class="text-sm sm:text-base font-black text-neutral-900 mt-1 font-display">{{ $lastInvoice?->invoice_date ? $lastInvoice->invoice_date->format('d M Y') : '—' }}</p>
            </div>
        </div>
    </div>

    <!-- AI Insights Banner -->
    @if($customer->aiInsights->count() > 0)
        <div class="bg-[#F3FED4]/60 border border-[#D7FF53] rounded-2xl sm:rounded-3xl p-4 sm:p-6 shadow-xs">
            <h3 class="font-extrabold text-xs text-[#091315] uppercase tracking-wider mb-3 font-display flex items-center gap-1.5">
                <span>⚡</span>
                <span>AI Sales &amp; Opportunity Recommendations</span>
            </h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach($customer->aiInsights as $ins)
                    <div class="bg-white rounded-2xl p-4 border border-neutral-200/80 shadow-2xs space-y-2">
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-xs font-black text-neutral-900 font-display">{{ $ins->summary }}</span>
                            <span class="text-[9px] font-mono font-bold uppercase px-2 py-0.5 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80">
                                {{ str_replace('_', ' ', $ins->insight_type) }}
                            </span>
                        </div>
                        <p class="text-xs text-neutral-600 leading-relaxed">{{ $ins->rationale }}</p>
                        <div class="p-2.5 bg-emerald-50 rounded-xl border border-emerald-200/80 text-xs text-emerald-950 font-medium flex items-center gap-1.5">
                            <span>💡</span>
                            <span><b>Action:</b> {{ $ins->recommended_action }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <!-- Profile Tabs -->
    <div class="flex items-center gap-1.5 p-1.5 bg-[#F5F6F8] rounded-full border border-neutral-200/80 overflow-x-auto touch-scroll max-w-full">
        <button type="button" @click="tab = 'overview'" :class="tab === 'overview' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Overview, Insights &amp; Analytics
        </button>
        <button type="button" @click="tab = 'reorder'" :class="tab === 'reorder' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Reorder Opportunities ({{ $reorderData['open_opportunities_count'] ?? 0 }})
        </button>
        <button type="button" @click="tab = 'samples'" :class="tab === 'samples' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Samples ({{ count($customer->samples) }})
        </button>
        <button type="button" @click="tab = 'quotations'" :class="tab === 'quotations' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Quotations ({{ count($customer->quotations) }})
        </button>
        <button type="button" @click="tab = 'sales_orders'" :class="tab === 'sales_orders' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Sales Orders ({{ count($customer->salesOrders) }})
        </button>
        <button type="button" @click="tab = 'shipments'" :class="tab === 'shipments' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Shipments &amp; LRs
        </button>
        <button type="button" @click="tab = 'invoices'" :class="tab === 'invoices' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Invoices ({{ count($customer->invoices) }})
        </button>
        <button type="button" @click="tab = 'payments'" :class="tab === 'payments' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Payments &amp; Ledger
        </button>
        <button type="button" @click="tab = 'documents'" :class="tab === 'documents' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'text-neutral-600 hover:text-neutral-900'" class="px-4 py-2 text-xs font-bold rounded-full whitespace-nowrap cursor-pointer transition-all font-display">
            Documents ({{ count($customer->documents) }})
        </button>
    </div>

    <!-- Tab Contents -->
    <div class="bg-white rounded-3xl border border-neutral-200/80 p-4 sm:p-6 lg:p-7 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">

        <!-- 1. OVERVIEW, DEMAND INSIGHTS, TRENDS, PROFITABILITY & REORDER SUMMARY -->
        <div x-show="tab === 'overview'" class="space-y-8 text-xs">
            <!-- Business Info & Contacts -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div class="space-y-3">
                    <h4 class="font-extrabold text-neutral-900 uppercase tracking-wide border-b border-neutral-100 pb-2 font-display">Business Information</h4>
                    <dl class="grid grid-cols-2 gap-3 p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60">
                        <div>
                            <dt class="text-[10px] text-neutral-400 font-bold uppercase font-mono">Legal Company Name</dt>
                            <dd class="font-bold text-neutral-900 mt-0.5">{{ $customer->company_name }}</dd>
                        </div>
                        <div>
                            <dt class="text-[10px] text-neutral-400 font-bold uppercase font-mono">Customer Code</dt>
                            <dd class="font-mono font-bold text-neutral-900 mt-0.5">{{ $customer->customer_code }}</dd>
                        </div>
                        <div>
                            <dt class="text-[10px] text-neutral-400 font-bold uppercase font-mono">GSTIN</dt>
                            <dd class="font-mono font-bold text-neutral-900 mt-0.5">{{ $customer->gst_number ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-[10px] text-neutral-400 font-bold uppercase font-mono">Payment Terms</dt>
                            <dd class="font-bold text-neutral-900 mt-0.5">{{ $customer->payment_terms_days }} Days Credit</dd>
                        </div>
                        <div class="col-span-2">
                            <dt class="text-[10px] text-neutral-400 font-bold uppercase font-mono">Factory / Godown Address</dt>
                            <dd class="text-neutral-700 mt-0.5">{{ $customer->address_line ?? 'Address on file' }} ({{ $customer->city ?: '—' }}, {{ $customer->state ?: 'India' }})</dd>
                        </div>
                    </dl>
                </div>

                <div class="space-y-3">
                    <h4 class="font-extrabold text-neutral-900 uppercase tracking-wide border-b border-neutral-100 pb-2 font-display">Contacts</h4>
                    @forelse($customer->contacts as $c)
                        <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-1">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-neutral-900">{{ $c->name ?: ($customer->primary_contact_person ?? 'Primary Contact') }}</span>
                                <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800">{{ $c->designation ?? ($c->is_primary ? 'Primary' : 'Contact') }}</span>
                            </div>
                            <p class="text-neutral-600 font-mono">Phone: {{ $c->phone ?: ($customer->primary_phone ?? '—') }}</p>
                            <p class="text-neutral-600">Email: {{ $c->email ?: ($customer->primary_email ?? '—') }}</p>
                        </div>
                    @empty
                        <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-1">
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-neutral-900">{{ $customer->primary_contact_person ?? 'Primary Contact' }}</span>
                                <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800">Primary</span>
                            </div>
                            <p class="text-neutral-600 font-mono">Phone: {{ $customer->primary_phone ?? '—' }}</p>
                            <p class="text-neutral-600">Email: {{ $customer->primary_email ?? '—' }}</p>
                        </div>
                    @endforelse
                </div>
            </div>

            <!-- Product-Wise Orders & Fulfillment Widget -->
            @include('customers.partials.product_fulfillment_widget', ['customer' => $customer])

            <!-- Analytics Date Range Filter + Chart.js Sales & Quantity Trends (Sec 5.2) -->
            <div class="bg-[#FAFAFA] rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 space-y-5">
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-4 border-b border-neutral-200/70">
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-lg">📈</span>
                            <h4 class="font-extrabold text-sm sm:text-base text-neutral-900 font-display">Sales, Quantity &amp; Receivables Trends</h4>
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold bg-white text-neutral-700 border border-neutral-200/80">
                                {{ $dateFilter['label'] }}
                            </span>
                        </div>
                        <p class="text-xs text-neutral-500 mt-1">All trends are derived directly from confirmed sales orders, shipment dispatches, tax invoices, and bank payment receipts.</p>
                    </div>

                    <form method="GET" action="{{ route('customers.show', $customer) }}" class="flex items-center gap-2 flex-wrap" x-data="{ rng: '{{ $dateFilter['range'] }}' }">
                        <select name="range" x-model="rng" class="px-3 py-1.5 bg-white border border-neutral-200 rounded-xl font-bold text-neutral-800 text-xs focus:ring-2 focus:ring-[#091315] cursor-pointer">
                            <option value="6m">Last 6 Months</option>
                            <option value="12m">Last 12 Months</option>
                            <option value="fy">Current Financial Year</option>
                            <option value="all">All Time</option>
                            <option value="custom">Custom Range</option>
                        </select>
                        <input x-show="rng === 'custom'" x-cloak type="date" name="from" value="{{ $dateFilter['from'] }}" class="px-2.5 py-1.5 bg-white border border-neutral-200 rounded-xl font-mono text-xs">
                        <input x-show="rng === 'custom'" x-cloak type="date" name="to" value="{{ $dateFilter['to'] }}" class="px-2.5 py-1.5 bg-white border border-neutral-200 rounded-xl font-mono text-xs">
                        <button type="submit" class="px-3.5 py-1.5 rounded-xl bg-[#091315] text-[#D7FF53] font-bold text-xs cursor-pointer hover:bg-black transition-all">
                            Apply Filter
                        </button>
                    </form>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <!-- 1. Monthly Sales Trend -->
                    <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-2">
                        <div class="flex items-center justify-between">
                            <h5 class="font-extrabold text-xs text-neutral-900 font-display">Monthly Sales Trend (Invoiced ₹)</h5>
                            <span class="text-[10px] font-mono text-neutral-400">Tax Invoices</span>
                        </div>
                        <div class="h-56">
                            <canvas id="chartMonthlySales"></canvas>
                        </div>
                    </div>

                    <!-- 2. Monthly Quantity Trend -->
                    <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-2">
                        <div class="flex items-center justify-between">
                            <h5 class="font-extrabold text-xs text-neutral-900 font-display">Monthly Quantity Trend (Ordered vs Supplied)</h5>
                            <span class="text-[10px] font-mono text-neutral-400">Confirmed vs Dispatched</span>
                        </div>
                        <div class="h-56">
                            <canvas id="chartMonthlyQty"></canvas>
                        </div>
                    </div>

                    <!-- 3. Yearly Sales -->
                    <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-2">
                        <div class="flex items-center justify-between">
                            <h5 class="font-extrabold text-xs text-neutral-900 font-display">Yearly Sales Trend (Financial Years)</h5>
                            <span class="text-[10px] font-mono text-neutral-400">FY Revenue</span>
                        </div>
                        <div class="h-56">
                            <canvas id="chartYearlySales"></canvas>
                        </div>
                    </div>

                    <!-- 4. Product-Wise Demand / Mix -->
                    <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-2">
                        <div class="flex items-center justify-between">
                            <h5 class="font-extrabold text-xs text-neutral-900 font-display">Product-Wise Demand Mix (Confirmed Ordered)</h5>
                            <span class="text-[10px] font-mono text-neutral-400">Top Products</span>
                        </div>
                        <div class="h-56">
                            <canvas id="chartProductMix"></canvas>
                        </div>
                    </div>

                    <!-- 5. Outstanding Payment Trend (Full Width) -->
                    <div class="lg:col-span-2 bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-2">
                        <div class="flex items-center justify-between flex-wrap gap-2">
                            <h5 class="font-extrabold text-xs text-neutral-900 font-display">Outstanding Payment &amp; Collection Trend</h5>
                            <span class="text-[10px] font-mono text-neutral-400">Billed vs Cash/Bank Collections (excl. ADVANCE_OFFSET) vs Net AR</span>
                        </div>
                        <div class="h-60">
                            <canvas id="chartOutstandingTrend"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Product-Wise Demand Insights (Sec 5.3) -->
            <div class="bg-[#FAFAFA] rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-neutral-200/70">
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-lg">📊</span>
                            <h4 class="font-extrabold text-sm sm:text-base text-neutral-900 font-display">Product-Wise Demand Insights</h4>
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold bg-[#F3FED4] text-[#091315] border border-[#D7FF53]">
                                Period: {{ $demandInsights['period_label'] }} ({{ $demandInsights['months_count'] }} {{ Str::plural('month', $demandInsights['months_count']) }})
                            </span>
                        </div>
                        <p class="text-xs text-neutral-500 mt-1">
                            Order-based demand projection comparing <b>Confirmed Ordered</b> vs <b>Actual Supplied</b> vs <b>Estimated Annual Requirements</b> (not actual plant consumption).
                        </p>
                    </div>
                </div>

                @if($demandInsights['items']->isEmpty())
                    <div class="p-8 text-center bg-white rounded-2xl border border-dashed border-neutral-200 text-neutral-500">
                        No confirmed product orders found in the reporting window ({{ $demandInsights['period_label'] }}).
                    </div>
                @else
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        @foreach($demandInsights['items'] as $dItem)
                            @php $dUom = $dItem->uom ?: 'KG'; @endphp
                            <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-3 shadow-2xs">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <h5 class="font-bold text-sm text-neutral-900 font-display">{{ $dItem->product_name }}</h5>
                                        <p class="text-[11px] font-mono text-neutral-500 mt-0.5">
                                            {{ $dItem->product_code ?: 'SKU' }} · {{ $dItem->orders_count }} Confirmed {{ Str::plural('Order', $dItem->orders_count) }}
                                            · Latest Order: <b class="text-neutral-800">{{ $dItem->latest_confirmed_order_date ? $dItem->latest_confirmed_order_date->format('d M Y') : '—' }}</b>
                                        </p>
                                    </div>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-[#F5F6F8] text-neutral-700 border border-neutral-200">
                                        {{ $dUom }}
                                    </span>
                                </div>

                                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-center font-mono">
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] font-bold text-neutral-400 uppercase block">Confirmed Ordered</span>
                                        <span class="font-black text-xs text-neutral-900">{{ number_format($dItem->total_ordered, 2) }} {{ $dUom }}</span>
                                    </div>
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] font-bold text-emerald-600 uppercase block">Actual Supplied</span>
                                        <span class="font-black text-xs text-emerald-700">{{ number_format($dItem->total_supplied, 2) }} {{ $dUom }}</span>
                                    </div>
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] font-bold {{ $dItem->remaining_qty > 0 ? 'text-amber-700' : 'text-neutral-400' }} uppercase block">Remaining Open</span>
                                        <span class="font-black text-xs {{ $dItem->remaining_qty > 0 ? 'text-amber-600' : 'text-neutral-400' }}">{{ number_format($dItem->remaining_qty, 2) }} {{ $dUom }}</span>
                                    </div>
                                </div>

                                <div class="grid grid-cols-2 gap-2 text-center font-mono">
                                    <div class="bg-[#091315] text-white p-2.5 rounded-xl">
                                        <span class="text-[9px] font-bold text-neutral-300 uppercase block">Avg Monthly Ordered</span>
                                        <span class="font-black text-xs text-[#D7FF53]">{{ number_format($dItem->avg_monthly_ordered, 2) }} {{ $dUom }}/mo</span>
                                    </div>
                                    <div class="bg-[#F3FED4] text-[#091315] p-2.5 rounded-xl border border-[#D7FF53]">
                                        <span class="text-[9px] font-bold uppercase block">Est. Annual Requirement</span>
                                        <span class="font-black text-xs">{{ number_format($dItem->estimated_yearly_requirement, 2) }} {{ $dUom }}/yr</span>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <!-- Product-Wise Profitability Analysis (Sec 5.4) -->
            <div class="bg-[#FAFAFA] rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-neutral-200/70">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="text-lg">💹</span>
                            <h4 class="font-extrabold text-sm sm:text-base text-neutral-900 font-display">Product-Wise Profitability</h4>
                        </div>
                        <p class="text-xs text-neutral-500 mt-1">
                            Uses latest confirmed selling price and configured product standard cost. Missing or zero costs are flagged safely without fabricating margins.
                        </p>
                    </div>
                </div>

                @if($profitabilityRows->isEmpty())
                    <div class="p-8 text-center bg-white rounded-2xl border border-dashed border-neutral-200 text-neutral-500">
                        No confirmed order or invoice product lines found to calculate profitability.
                    </div>
                @else
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        @foreach($profitabilityRows as $pRow)
                            @php $pUom = $pRow->uom ?: 'KG'; @endphp
                            <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-3 shadow-2xs">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <h5 class="font-bold text-sm text-neutral-900 font-display">{{ $pRow->product_name }}</h5>
                                        <span class="text-[11px] font-mono text-neutral-500 block mt-0.5">
                                            {{ $pRow->price_source }} {{ $pRow->price_date ? '· ' . $pRow->price_date->format('d M Y') : '' }}
                                        </span>
                                    </div>
                                    @if($pRow->cost_available && $pRow->price_available)
                                        <span class="px-2.5 py-1 rounded-full text-[10px] font-mono font-black {{ $pRow->gross_profit >= 0 ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-rose-50 text-rose-800 border border-rose-200' }}">
                                            {{ number_format($pRow->profit_margin_pct, 2) }}% Margin
                                        </span>
                                    @else
                                        <span class="px-2.5 py-1 rounded-full text-[10px] font-mono font-bold bg-amber-50 text-amber-800 border border-amber-200">
                                            {{ !$pRow->cost_available ? 'Cost data unavailable' : 'Price unavailable' }}
                                        </span>
                                    @endif
                                </div>

                                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-center font-mono">
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] font-bold text-neutral-400 uppercase block">Selling Price</span>
                                        <span class="font-black text-xs text-neutral-900">
                                            {{ $pRow->price_available ? '₹' . number_format($pRow->selling_price, 2) . '/' . $pUom : 'Unavailable' }}
                                        </span>
                                    </div>
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] font-bold text-neutral-400 uppercase block">Product Cost</span>
                                        <span class="font-black text-xs {{ $pRow->cost_available ? 'text-neutral-900' : 'text-amber-700' }}">
                                            {{ $pRow->cost_available ? '₹' . number_format($pRow->standard_cost, 2) . '/' . $pUom : 'Cost data unavailable' }}
                                        </span>
                                    </div>
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] font-bold text-neutral-400 uppercase block">Gross Profit</span>
                                        @if($pRow->cost_available && $pRow->price_available)
                                            <span class="font-black text-xs {{ $pRow->gross_profit >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                                                ₹{{ number_format($pRow->gross_profit, 2) }}/{{ $pUom }}
                                            </span>
                                        @else
                                            <span class="font-bold text-xs text-neutral-400">—</span>
                                        @endif
                                    </div>
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] font-bold text-neutral-400 uppercase block">Margin % / Ratio</span>
                                        @if($pRow->cost_available && $pRow->price_available)
                                            <span class="font-black text-xs text-neutral-900">
                                                {{ number_format($pRow->profit_margin_pct, 2) }}% ({{ number_format($pRow->profit_ratio, 2) }})
                                            </span>
                                        @else
                                            <span class="font-bold text-xs text-neutral-400">—</span>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        <!-- 2. PRODUCT-WISE REORDER OPPORTUNITIES TAB (Sec 5.5) -->
        <div x-show="tab === 'reorder'" class="space-y-6 text-xs">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-4 sm:p-5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                <div>
                    <div class="flex items-center gap-2.5 flex-wrap">
                        <span class="text-lg">🔁</span>
                        <h4 class="font-extrabold text-sm sm:text-base text-neutral-900 font-display">Product-Wise Reorder Opportunities</h4>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-black bg-[#091315] text-[#D7FF53]">
                            Threshold: {{ number_format($reorderThresholdPct, 0) }}% Fulfilled
                        </span>
                    </div>
                    <p class="text-xs text-neutral-500 mt-1">
                        Tracks confirmed open orders, remaining supply balances, monthly/yearly order vs supply history, and conversational follow-up prompts.
                    </p>
                </div>

                @can('checkReorder', $customer)
                    <form action="{{ route('customers.reorder.check', $customer) }}" method="POST" class="shrink-0">
                        @csrf
                        <button type="submit" class="px-4 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer flex items-center gap-1.5">
                            <span>⚡</span>
                            <span>Run Reorder Opportunity Check</span>
                        </button>
                    </form>
                @endcan
            </div>

            @if($reorderData['cards']->isEmpty())
                <div class="p-8 text-center bg-white rounded-2xl border border-dashed border-neutral-200 text-neutral-500">
                    No confirmed orders available for reorder analysis yet.
                </div>
            @else
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    @foreach($reorderData['cards'] as $rCard)
                        @php $rUom = $rCard->uom ?: 'KG'; @endphp
                        <div class="bg-white rounded-2xl border {{ $rCard->meets_threshold ? 'border-[#D7FF53] ring-2 ring-[#D7FF53]/40' : 'border-neutral-200/80' }} p-4 sm:p-5 space-y-4 shadow-2xs">
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <h5 class="font-black text-sm text-neutral-900 font-display">{{ $rCard->product_name }}</h5>
                                        @if($rCard->meets_threshold)
                                            <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-black bg-[#F3FED4] text-[#091315] border border-[#D7FF53]">
                                                🔥 Reorder Ready (≥{{ number_format($reorderThresholdPct, 0) }}%)
                                            </span>
                                        @endif
                                    </div>
                                    <span class="text-[11px] font-mono text-neutral-500 block mt-0.5">
                                        Latest Rate: ₹{{ number_format($rCard->latest_rate, 2) }}/{{ $rUom }} · Fulfillment: {{ $rCard->fulfillment_pct }}%
                                    </span>
                                </div>
                            </div>

                            <div class="grid grid-cols-3 gap-2 text-center font-mono">
                                <div class="bg-[#F5F6F8] p-2.5 rounded-xl border border-neutral-200/60">
                                    <span class="text-[9px] uppercase font-bold text-neutral-400 block">Confirmed Ordered</span>
                                    <span class="font-black text-xs text-neutral-900">{{ number_format($rCard->total_ordered, 2) }} {{ $rUom }}</span>
                                </div>
                                <div class="bg-[#F5F6F8] p-2.5 rounded-xl border border-neutral-200/60">
                                    <span class="text-[9px] uppercase font-bold text-emerald-600 block">Actual Supplied</span>
                                    <span class="font-black text-xs text-emerald-700">{{ number_format($rCard->total_supplied, 2) }} {{ $rUom }}</span>
                                </div>
                                <div class="p-2.5 rounded-xl border {{ $rCard->total_remaining > 0 ? 'bg-amber-50/70 border-amber-200' : 'bg-[#F5F6F8] border-neutral-200/60' }}">
                                    <span class="text-[9px] uppercase font-bold {{ $rCard->total_remaining > 0 ? 'text-amber-700' : 'text-neutral-400' }} block">Remaining Qty</span>
                                    <span class="font-black text-xs {{ $rCard->total_remaining > 0 ? 'text-amber-700' : 'text-neutral-400' }}">{{ number_format($rCard->total_remaining, 2) }} {{ $rUom }}</span>
                                </div>
                            </div>

                            <!-- Open Confirmed Orders -->
                            @if($rCard->open_orders->isNotEmpty())
                                <div class="space-y-1.5">
                                    <span class="text-[10px] font-bold uppercase font-mono text-neutral-400 block">Open Confirmed Orders</span>
                                    @foreach($rCard->open_orders as $openOrd)
                                        <div class="flex items-center justify-between p-2 rounded-xl bg-[#F5F6F8] border border-neutral-200/60 font-mono text-[11px]">
                                            <span class="font-bold text-neutral-900">{{ $openOrd->order_number }}</span>
                                            <span>
                                                Sup {{ number_format($openOrd->supplied_qty) }}/{{ number_format($openOrd->ordered_qty) }} {{ $rUom }}
                                                (<b class="{{ $openOrd->meets_threshold ? 'text-emerald-700' : 'text-amber-700' }}">{{ $openOrd->fulfillment_pct }}%</b> · Rem: <b>{{ number_format($openOrd->remaining_qty) }}</b>)
                                            </span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif

                            <!-- Monthly & Yearly Ordered vs Supplied History -->
                            @if(!empty($rCard->monthly_history) || !empty($rCard->yearly_history))
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-1">
                                    <div class="p-2.5 bg-[#F5F6F8] rounded-xl border border-neutral-200/60 space-y-1">
                                        <span class="text-[9px] font-bold uppercase font-mono text-neutral-400 block">Monthly History</span>
                                        @foreach($rCard->monthly_history as $mLabel => $mStats)
                                            <div class="flex items-center justify-between text-[10px] font-mono">
                                                <span class="text-neutral-600">{{ $mLabel }}</span>
                                                <span class="font-bold text-neutral-900">{{ number_format($mStats['ordered']) }} / <span class="text-emerald-700">{{ number_format($mStats['supplied']) }}</span> {{ $rUom }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                    <div class="p-2.5 bg-[#F5F6F8] rounded-xl border border-neutral-200/60 space-y-1">
                                        <span class="text-[9px] font-bold uppercase font-mono text-neutral-400 block">Yearly History</span>
                                        @foreach($rCard->yearly_history as $yLabel => $yStats)
                                            <div class="flex items-center justify-between text-[10px] font-mono">
                                                <span class="text-neutral-600">{{ $yLabel }}</span>
                                                <span class="font-bold text-neutral-900">{{ number_format($yStats['ordered']) }} / <span class="text-emerald-700">{{ number_format($yStats['supplied']) }}</span> {{ $rUom }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            <!-- Conversational Follow-up Framing -->
                            <div class="p-3 bg-[#F3FED4]/60 border border-[#D7FF53] rounded-xl space-y-2">
                                <span class="text-[10px] font-extrabold uppercase font-mono text-[#091315] block">💬 Suggested Sales Follow-Up</span>
                                <p class="text-xs text-neutral-800 leading-relaxed">{{ $rCard->followup_prompt }}</p>
                                <div class="flex justify-end">
                                    <button
                                        type="button"
                                        @click="msg = @js($rCard->followup_prompt); whatsappOpen = true"
                                        class="px-3 py-1 rounded-full text-[11px] font-bold bg-[#091315] text-[#D7FF53] hover:bg-black cursor-pointer transition-colors"
                                    >
                                        💬 Send on WhatsApp
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- 3. PAYMENTS / OUTSTANDING TAB -->
        <div x-show="tab === 'payments'" class="space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h4 class="font-extrabold text-sm text-neutral-900 font-display">Receivables &amp; Payment Receipts</h4>
                    <p class="text-xs text-neutral-500">Total Received Payments strictly excludes internal ADVANCE_OFFSET rows to prevent double-counting.</p>
                </div>
                <a href="{{ route('customers.ledger', $customer) }}" class="px-4 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] transition-all">
                    📒 Open Full Statement &amp; CSV Ledger
                </a>
            </div>

            <!-- Financial Overview Header -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-[#F5F6F8] p-4 rounded-2xl border border-neutral-200/60 shadow-2xs">
                    <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Lifetime Billed Revenue</span>
                    <p class="text-lg font-black text-neutral-900 font-display mt-1">{{ formatINR($totalInvoicedDisplay) }}</p>
                </div>
                <div class="bg-emerald-50/60 p-4 rounded-2xl border border-emerald-200/80 shadow-2xs">
                    <span class="text-[10px] font-bold text-emerald-700 uppercase font-mono block">Total Received Payments</span>
                    <p class="text-lg font-black text-emerald-700 font-display mt-1">{{ formatINR($totalReceivedPayments) }}</p>
                    @if($totalAdvanceOffsets > 0)
                        <span class="text-[10px] font-mono text-neutral-500 block mt-0.5">+ {{ formatINR($totalAdvanceOffsets) }} internal advance offsets</span>
                    @endif
                </div>
                <div class="bg-blue-50/60 p-4 rounded-2xl border border-blue-200/80 shadow-2xs">
                    <span class="text-[10px] font-bold text-blue-700 uppercase font-mono block">Unadjusted PO Advances</span>
                    <p class="text-lg font-black text-blue-700 font-display mt-1">{{ formatINR($unadjustedAdvances ?? 0) }}</p>
                </div>
                <div class="p-4 rounded-2xl border shadow-2xs {{ $netOutstanding > 0 ? 'bg-rose-50/60 border-rose-200/80' : 'bg-emerald-50/60 border-emerald-200/80' }}">
                    <span class="text-[10px] font-bold uppercase font-mono block {{ $netOutstanding > 0 ? 'text-rose-700' : 'text-emerald-700' }}">Net Outstanding Balance</span>
                    <p class="text-lg font-black font-display mt-1 {{ $netOutstanding > 0 ? 'text-rose-700' : 'text-emerald-700' }}">
                        {{ formatINR($netOutstanding) }}
                    </p>
                </div>
            </div>

            <!-- Payment Receipts History Section -->
            <div class="space-y-3">
                <div class="flex items-center justify-between">
                    <div>
                        <h4 class="font-extrabold text-sm text-neutral-900 font-display">Payment &amp; Advance Receipts</h4>
                        <p class="text-xs text-neutral-500 font-medium">Recorded payment entries, RTGS/NEFT transaction references, and allocations</p>
                    </div>
                    <span class="font-mono text-xs font-bold px-2.5 py-0.5 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80">
                        {{ $customer->paymentReceipts->count() }} {{ Str::plural('Receipt', $customer->paymentReceipts->count()) }}
                    </span>
                </div>

                @if($customer->paymentReceipts->isEmpty())
                    <div class="p-8 text-center bg-[#F5F6F8] rounded-2xl border border-dashed border-neutral-200 space-y-2">
                        <div class="text-3xl">💸</div>
                        <p class="font-extrabold text-sm text-neutral-800 font-display">No Payment Receipts Recorded</p>
                        <p class="text-xs text-neutral-500 max-w-md mx-auto">
                            Payment receipts booked against Sales Orders or Tax Invoices will appear here with mode, reference, and allocation details.
                        </p>
                    </div>
                @else
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        @foreach($customer->paymentReceipts as $rcpt)
                            @php $isOffset = strtoupper((string) $rcpt->payment_mode) === 'ADVANCE_OFFSET'; @endphp
                            <div class="bg-white rounded-2xl border {{ $isOffset ? 'border-blue-200/80 bg-blue-50/20' : 'border-neutral-200/80' }} p-4 shadow-2xs space-y-3">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="font-mono font-black text-sm text-neutral-900">{{ $rcpt->receipt_number }}</span>
                                            <span class="text-[10px] font-mono font-bold uppercase px-2 py-0.5 rounded-full {{ $isOffset ? 'bg-blue-50 text-blue-800 border border-blue-200' : 'bg-emerald-50 text-emerald-800 border border-emerald-200' }}">
                                                {{ $isOffset ? 'Internal Advance Offset' : str_replace('_', ' ', $rcpt->receipt_type) }}
                                            </span>
                                        </div>
                                        <p class="text-xs text-neutral-500 font-mono mt-0.5">
                                            Date: {{ $rcpt->receipt_date ? $rcpt->receipt_date->format('d M Y') : '—' }} · Mode: <b class="text-neutral-800">{{ $rcpt->payment_mode ?? 'RTGS' }}</b>
                                        </p>
                                    </div>
                                    <div class="text-right">
                                        <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">{{ $isOffset ? 'Adjusted' : 'Amount Received' }}</span>
                                        <span class="font-black text-base {{ $isOffset ? 'text-blue-700' : 'text-emerald-700' }} font-display">{{ formatINR($rcpt->amount_received) }}</span>
                                    </div>
                                </div>

                                <div class="p-2.5 bg-[#F5F6F8] rounded-xl border border-neutral-200/60 text-xs space-y-1">
                                    @if($rcpt->salesOrder)
                                        <div class="flex items-center justify-between">
                                            <span class="text-neutral-500">Linked Sales Order:</span>
                                            <span class="font-mono font-bold text-neutral-800">PO #{{ $rcpt->salesOrder->order_number }}</span>
                                        </div>
                                    @endif
                                    @if($rcpt->invoice)
                                        <div class="flex items-center justify-between">
                                            <span class="text-neutral-500">Linked Invoice:</span>
                                            <span class="font-mono font-bold text-neutral-800">{{ $rcpt->invoice->invoice_number }}</span>
                                        </div>
                                    @endif
                                    @if($rcpt->reference_number)
                                        <div class="flex items-center justify-between">
                                            <span class="text-neutral-500">UTR / Ref:</span>
                                            <span class="font-mono text-neutral-700">{{ $rcpt->reference_number }}</span>
                                        </div>
                                    @endif
                                    @if(!$rcpt->salesOrder && !$rcpt->invoice && !$rcpt->reference_number)
                                        <span class="text-neutral-400 italic">Direct Account Credit</span>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <!-- Standalone Credit & Debit Notes Section -->
            @php
                $standaloneNotes = $customer->creditDebitNotes->whereNull('invoice_id');
            @endphp
            @if($standaloneNotes->isNotEmpty())
                <div class="space-y-3 pt-4 border-t border-neutral-100">
                    <div class="flex items-center justify-between">
                        <h4 class="font-extrabold text-sm text-neutral-900 font-display">Standalone Credit &amp; Debit Adjustments</h4>
                        <span class="font-mono text-xs font-bold px-2 py-0.5 rounded-full bg-neutral-100 text-neutral-700">
                            {{ $standaloneNotes->count() }} Notes
                        </span>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        @foreach($standaloneNotes as $note)
                            <div class="bg-white rounded-2xl border border-neutral-200/80 p-3.5 shadow-2xs space-y-2">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('credit-debit-notes.show', $note) }}" class="font-mono font-bold text-xs text-neutral-900 hover:underline">{{ $note->note_number }}</a>
                                        <span class="px-2 py-0.5 rounded-full text-[9px] font-mono font-bold uppercase {{ in_array($note->note_type, ['CREDIT_NOTE', 'CREDIT']) ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-rose-50 text-rose-800 border border-rose-200' }}">
                                            {{ in_array($note->note_type, ['CREDIT_NOTE', 'CREDIT']) ? 'Credit Note (-)' : 'Debit Note (+)' }}
                                        </span>
                                    </div>
                                    <span class="font-mono font-black text-xs text-neutral-900">{{ formatINR($note->total_amount) }}</span>
                                </div>
                                <p class="text-xs text-neutral-500">{{ $note->reason ?? 'Account adjustment' }} · <span class="font-mono">{{ $note->note_date ? $note->note_date->format('d M Y') : '—' }}</span></p>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <!-- 4. SALES ORDERS TAB -->
        <div x-show="tab === 'sales_orders'" class="space-y-6">
            @include('customers.partials.product_fulfillment_widget', ['customer' => $customer])

            @if($customer->salesOrders->isEmpty())
                <div class="p-8 text-center bg-[#F5F6F8] rounded-2xl border border-dashed border-neutral-200 space-y-2">
                    <div class="text-3xl">📋</div>
                    <p class="font-extrabold text-sm text-neutral-800 font-display">No Sales Orders Recorded</p>
                    <p class="text-xs text-neutral-500 max-w-sm mx-auto">
                        Sales orders confirmed for this client will appear here with product line items, dispatch fulfillment, and PO documents.
                    </p>
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    @foreach($customer->salesOrders as $so)
                        @php
                            $totalQ = $so->items->sum('order_qty');
                            $shippedQ = $so->items->sum('shipped_qty');
                            $balanceQ = $so->items->sum('balance_qty');
                            $poDoc = $so->poDocument ?? $so->documents->where('document_type', 'PO')->first();
                        @endphp
                        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs hover:border-neutral-300 transition-all space-y-3">
                            <div class="flex items-start justify-between gap-2 pb-2.5 border-b border-neutral-100">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono font-black text-sm text-neutral-900">{{ $so->order_number }}</span>
                                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded-full {{ $so->status === 'COMPLETED' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-amber-50 text-amber-800 border border-amber-200' }}">
                                            {{ str_replace('_', ' ', $so->status) }}
                                        </span>
                                    </div>
                                    <p class="text-xs text-neutral-500 font-mono mt-0.5">
                                        Date: {{ $so->order_date ? $so->order_date->format('d M Y') : '—' }}
                                    </p>
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <span class="font-black text-sm text-neutral-900 font-display">{{ formatINR($so->total_amount) }}</span>
                                    @if($poDoc)
                                        <div class="inline-flex items-center gap-1 ml-1">
                                            <a href="{{ route('documents.preview', $poDoc) }}" target="_blank" class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-[#091315] text-[#D7FF53] hover:bg-black transition-colors" title="Preview Customer PO Document">
                                                📄 PO
                                            </a>
                                            <a href="{{ route('documents.download', $poDoc) }}" class="p-0.5 text-neutral-600 hover:text-neutral-900 text-xs" title="Download">
                                                📥
                                            </a>
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <div class="space-y-1.5 text-xs">
                                <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Order Items &amp; Rates</span>
                                @foreach($so->items as $it)
                                    @php $itUom = $it->product?->uom ?: 'KG'; @endphp
                                    <div class="flex items-center justify-between p-2 bg-[#F5F6F8] rounded-xl text-neutral-800">
                                        <span class="font-medium truncate">{{ $it->product->product_name ?? 'Product' }}</span>
                                        <span class="font-mono font-bold text-neutral-900 shrink-0 ml-2">
                                            {{ number_format($it->order_qty) }} {{ $itUom }} @ ₹{{ $it->rate }}/{{ $itUom }}
                                        </span>
                                    </div>
                                @endforeach
                            </div>

                            <div class="grid grid-cols-3 gap-2 text-center text-xs font-mono pt-1">
                                <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                    <span class="text-[9px] uppercase font-bold text-neutral-400 block">Ordered</span>
                                    <span class="font-black text-neutral-900 text-xs mt-0.5 block">{{ number_format($totalQ) }}</span>
                                </div>
                                <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                    <span class="text-[9px] uppercase font-bold text-emerald-600 block">Supplied</span>
                                    <span class="font-black text-emerald-600 text-xs mt-0.5 block">{{ number_format($shippedQ) }}</span>
                                </div>
                                <div class="p-2 rounded-xl border {{ $balanceQ > 0 ? 'bg-amber-50/60 border-amber-200/80' : 'bg-[#F5F6F8] border-neutral-200/60' }}">
                                    <span class="text-[9px] uppercase font-bold {{ $balanceQ > 0 ? 'text-amber-700' : 'text-neutral-400' }} block">Balance</span>
                                    <span class="font-black text-xs mt-0.5 block {{ $balanceQ > 0 ? 'text-amber-600' : 'text-neutral-400' }}">{{ number_format($balanceQ) }}</span>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- 5. SHIPMENTS TAB (Tracking Buttons/URLs Removed) -->
        <div x-show="tab === 'shipments'" class="space-y-4">
            @php
                $shipments = $customer->salesOrders->flatMap->shipments;
            @endphp
            @if($shipments->isEmpty())
                <div class="p-8 text-center bg-white rounded-3xl border border-neutral-200/60 shadow-2xs space-y-2">
                    <div class="w-10 h-10 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center mx-auto text-lg">🚚</div>
                    <p class="font-extrabold text-sm text-neutral-800">No Shipments Found</p>
                    <p class="text-xs text-neutral-400">There are no commercial dispatches or shipments recorded for this customer yet.</p>
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    @foreach($shipments as $sh)
                        @php
                            $lrDoc = $sh->lrDocument ?? ($customer->documents->where('document_type', 'LR')->where('commercial_shipment_id', $sh->id)->first());
                        @endphp
                        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-3 shadow-2xs hover:shadow-xs transition-shadow">
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <span class="font-black text-sm text-neutral-900 block font-mono">{{ $sh->shipment_number }}</span>
                                    <span class="text-[11px] text-neutral-400 font-medium">{{ $sh->shipment_date ? $sh->shipment_date->format('d M Y') : '—' }}</span>
                                </div>
                                <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 uppercase">
                                    {{ $sh->status }}
                                </span>
                            </div>

                            <div class="p-3 bg-[#F5F6F8] rounded-xl border border-neutral-200/60 space-y-2 text-xs">
                                <div class="flex items-center justify-between">
                                    <span class="text-[10px] uppercase font-bold text-neutral-400">Transporter</span>
                                    <span class="font-bold text-neutral-800">{{ $sh->transporter }}</span>
                                </div>
                                <div class="flex items-center justify-between">
                                    <span class="text-[10px] uppercase font-bold text-neutral-400">LR Number</span>
                                    <span class="font-mono font-bold text-neutral-900">{{ $sh->lr_number ?: 'Pending LR' }}</span>
                                </div>
                            </div>

                            <div class="space-y-1.5 text-xs">
                                <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider block">Dispatched Items</span>
                                <div class="space-y-1">
                                    @foreach($sh->items as $it)
                                        @php $shUom = $it->salesOrderItem?->product?->uom ?: 'KG'; @endphp
                                        <div class="flex items-center justify-between text-neutral-700 bg-neutral-50 px-2 py-1 rounded-lg border border-neutral-100 text-[11px]">
                                            <span class="truncate pr-2">{{ $it->salesOrderItem->product->product_name ?? 'Item' }}</span>
                                            <span class="font-bold text-neutral-900 shrink-0">{{ number_format($it->quantity) }} {{ $shUom }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>

                            <div class="pt-2 border-t border-neutral-100 flex items-center justify-between">
                                <span class="text-[10px] font-bold text-neutral-400 uppercase">LR Document</span>
                                @if($lrDoc)
                                    <div class="inline-flex items-center gap-1.5">
                                        <a href="{{ route('documents.preview', $lrDoc) }}" target="_blank" class="px-2.5 py-1 rounded-lg text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200 hover:bg-amber-100 transition-colors" title="Preview Transporter Bilty / LR">
                                            🚚 View Bilty
                                        </a>
                                        <a href="{{ route('documents.download', $lrDoc) }}" class="p-1 rounded-lg text-neutral-600 hover:bg-neutral-100 text-xs" title="Download">
                                            📥
                                        </a>
                                    </div>
                                @else
                                    <span class="text-neutral-400 italic text-[11px]">No LR attached</span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- 6. INVOICES TAB -->
        <div x-show="tab === 'invoices'" class="space-y-4">
            @if($customer->invoices->isEmpty())
                <div class="p-8 text-center bg-white rounded-3xl border border-neutral-200/60 shadow-2xs space-y-2">
                    <div class="w-10 h-10 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center mx-auto text-lg">📄</div>
                    <p class="font-extrabold text-sm text-neutral-800">No Invoices Found</p>
                    <p class="text-xs text-neutral-400">There are no commercial invoices generated for this account yet.</p>
                </div>
            @else
                <div class="space-y-3">
                    @foreach($customer->invoices as $inv)
                        @php
                            $suppDoc = $inv->documents->where('document_type', 'INVOICE')->first();
                            $hasNotes = ($inv->total_debited_amount > 0 || $inv->total_credited_amount > 0);
                        @endphp
                        <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 shadow-2xs hover:border-neutral-300 transition-all space-y-3">
                            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-2.5 border-b border-neutral-100">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="font-mono font-black text-sm text-neutral-900">{{ $inv->invoice_number }}</span>
                                    <span class="text-xs text-neutral-500 font-mono">· Date: {{ $inv->invoice_date ? $inv->invoice_date->format('d M Y') : '—' }}</span>
                                    <span class="text-xs text-neutral-500 font-mono">· Due: {{ $inv->due_date ? $inv->due_date->format('d M Y') : '—' }}</span>
                                </div>
                                <div class="flex items-center gap-2">
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider font-mono {{ ($inv->status === 'PAID' || $inv->is_settled) ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : ($inv->due_date && $inv->due_date->isPast() && $inv->adjusted_balance_due > 0 ? 'bg-rose-50 text-rose-700 border border-rose-200 animate-pulse' : ($inv->amount_received > 0 ? 'bg-amber-50 text-amber-800 border border-amber-200' : 'bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80')) }}">
                                        @if($inv->status === 'PAID' || $inv->is_settled) ✓ Settled
                                        @elseif($inv->due_date && $inv->due_date->isPast() && $inv->adjusted_balance_due > 0) 🚨 Overdue
                                        @elseif($inv->status === 'PART_PAID' || $inv->amount_received > 0) ⚡ Part Paid
                                        @else ⏳ Issued
                                        @endif
                                    </span>
                                    <div class="inline-flex items-center gap-1.5">
                                        <a href="{{ route('invoices.pdf', $inv) }}" target="_blank" class="px-2.5 py-1 rounded-full text-[10px] font-extrabold bg-[#091315] text-[#D7FF53] hover:bg-black transition-colors" title="Official Tax Invoice PDF">
                                            📄 Tax Invoice
                                        </a>
                                        @if($suppDoc)
                                            <a href="{{ route('documents.preview', $suppDoc) }}" target="_blank" class="px-2 py-1 rounded-full text-[10px] font-extrabold bg-amber-50 text-amber-800 border border-amber-200 hover:bg-amber-100 transition-colors" title="View Supporting Document">
                                                📎 Doc
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            </div>

                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-center text-xs font-mono">
                                <div class="p-2 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60">
                                    <span class="text-[9px] uppercase tracking-wider text-neutral-400 font-bold block">Original Billed</span>
                                    <span class="font-black text-neutral-900 text-xs mt-0.5 block truncate">{{ formatINR($inv->total_amount) }}</span>
                                </div>
                                <div class="p-2 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60">
                                    <span class="text-[9px] uppercase tracking-wider text-neutral-400 font-bold block">Adjusted Total</span>
                                    <span class="font-black text-neutral-900 text-xs mt-0.5 block truncate">{{ formatINR($inv->adjusted_total_amount) }}</span>
                                    @if($hasNotes)
                                        <span class="text-[8px] text-amber-800 font-extrabold block truncate">
                                            @if($inv->total_debited_amount > 0) +{{ formatINR($inv->total_debited_amount) }} DN @endif
                                            @if($inv->total_credited_amount > 0) -{{ formatINR($inv->total_credited_amount) }} CN @endif
                                        </span>
                                    @endif
                                </div>
                                <div class="p-2 bg-emerald-50/50 rounded-2xl border border-emerald-100">
                                    <span class="text-[9px] uppercase tracking-wider text-emerald-700 font-bold block">Received</span>
                                    <span class="font-black text-emerald-700 text-xs mt-0.5 block truncate">{{ formatINR($inv->amount_received) }}</span>
                                </div>
                                <div class="p-2 rounded-2xl border {{ $inv->adjusted_balance_due > 0 ? 'bg-rose-50/50 border-rose-100' : 'bg-[#F5F6F8] border-neutral-200/60' }}">
                                    <span class="text-[9px] uppercase tracking-wider font-bold block {{ $inv->adjusted_balance_due > 0 ? 'text-rose-700' : 'text-neutral-400' }}">Remaining Due</span>
                                    <span class="font-black text-xs mt-0.5 block truncate {{ $inv->adjusted_balance_due > 0 ? 'text-rose-700' : 'text-neutral-400' }}">{{ formatINR($inv->adjusted_balance_due) }}</span>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- 7. QUOTATIONS TAB -->
        <div x-show="tab === 'quotations'" class="space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="font-extrabold text-sm text-neutral-900">Commercial Quotations &amp; Proforma Invoices</h3>
                    <p class="text-xs text-neutral-500">Historical rate quotations and formal proformas issued to {{ $customer->company_name }}</p>
                </div>
                <button
                    @click="isQuoteModalOpen = true"
                    type="button"
                    class="px-4 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-xs flex items-center gap-1.5 cursor-pointer"
                >
                    <span>➕</span>
                    <span>Generate New Quotation</span>
                </button>
            </div>

            @if($customer->quotations->isEmpty())
                <div class="p-8 text-center bg-white rounded-3xl border border-neutral-200/60 shadow-2xs space-y-2">
                    <div class="w-10 h-10 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center mx-auto text-lg">📑</div>
                    <p class="font-extrabold text-sm text-neutral-800">No Quotations Found</p>
                    <p class="text-xs text-neutral-400">No quotations generated for this customer yet. Click "Generate New Quotation" above.</p>
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    @foreach($customer->quotations as $quo)
                        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-3 shadow-2xs hover:shadow-xs transition-shadow flex flex-col justify-between">
                            <div class="space-y-3">
                                <div class="flex items-start justify-between gap-2">
                                    <div>
                                        <a href="{{ route('quotations.show', $quo) }}" target="_blank" class="font-black text-sm text-amber-700 hover:underline block font-mono">
                                            {{ $quo->quotation_number }}
                                        </a>
                                        <span class="text-[11px] text-neutral-400 font-medium">{{ $quo->quotation_date ? $quo->quotation_date->format('d M Y') : '—' }}</span>
                                    </div>
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800 uppercase">
                                        {{ $quo->status }}
                                    </span>
                                </div>

                                <div class="p-2.5 bg-[#F5F6F8] rounded-xl border border-neutral-200/60 space-y-1.5">
                                    <span class="text-[9px] uppercase tracking-wider font-bold text-neutral-400 block">Quoted Products</span>
                                    @foreach($quo->items as $it)
                                        <div class="flex items-center justify-between text-xs text-neutral-800">
                                            <span class="font-semibold truncate pr-2">{{ $it->product?->product_name ?? 'Item' }}</span>
                                            <span class="text-neutral-500 text-[11px] shrink-0">{{ number_format($it->quantity) }} {{ $it->product?->uom ?: 'KG' }} @ ₹{{ $it->rate }}</span>
                                        </div>
                                    @endforeach
                                </div>

                                <div class="grid grid-cols-3 gap-2 text-center">
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] uppercase font-bold text-neutral-400 block">Subtotal</span>
                                        <span class="font-bold text-xs text-neutral-700 mt-0.5 block truncate">{{ formatINR($quo->subtotal) }}</span>
                                    </div>
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] uppercase font-bold text-neutral-400 block">GST</span>
                                        <span class="font-bold text-xs text-neutral-500 mt-0.5 block truncate">{{ formatINR($quo->tax_amount) }}</span>
                                    </div>
                                    <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                                        <span class="text-[9px] uppercase font-bold text-neutral-800 block">Total</span>
                                        <span class="font-black text-xs text-neutral-900 mt-0.5 block truncate">{{ formatINR($quo->total_amount) }}</span>
                                    </div>
                                </div>
                            </div>

                            <div class="pt-3 border-t border-neutral-100 flex items-center justify-end gap-2">
                                <a href="{{ route('quotations.show', $quo) }}" target="_blank" class="px-2.5 py-1.5 rounded-lg bg-neutral-100 hover:bg-neutral-200 text-neutral-800 font-bold text-[11px] inline-flex items-center gap-1 transition-colors">
                                    📄 View PDF
                                </a>
                                <a
                                    href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $customer->primary_phone ?: '') }}?text={{ urlencode('Hi ' . ($customer->primary_contact_person ?: 'Sir') . ', sharing our official Quotation ' . $quo->quotation_number . ' for ' . formatINR($quo->total_amount) . '. View here: ' . route('quotations.show', $quo)) }}"
                                    target="_blank"
                                    class="px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold text-[11px] inline-flex items-center gap-1 transition-colors"
                                >
                                    💬 WhatsApp
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <!-- 8. SAMPLES TAB -->
        <div x-show="tab === 'samples'" class="space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="font-extrabold text-sm text-neutral-900">Commercial Evaluation Samples &amp; Lab Trials</h3>
                    <p class="text-xs text-neutral-500">Track sample dispatches, courier AWBs, and sensory trial approvals for {{ $customer->company_name }}</p>
                </div>
                <button
                    @click="isSampleModalOpen = true"
                    type="button"
                    class="px-4 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-xs flex items-center gap-1.5 cursor-pointer"
                >
                    <span>🧪</span>
                    <span>Dispatch New Sample</span>
                </button>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @forelse($customer->samples as $s)
                    <div class="bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 p-4 space-y-3 shadow-2xs">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="font-black text-sm text-neutral-900">{{ $s->product?->product_name ?? 'Sample Product' }}</span>
                                    <span class="px-2 py-0.5 rounded-md bg-amber-100 text-amber-800 font-extrabold text-[10px]">
                                        {{ $s->quantity }} {{ $s->uom }}
                                    </span>
                                </div>
                                <span class="text-[10px] text-neutral-500 font-mono">Sample #{{ $s->sample_number }} · Batch: {{ $s->batch_number ?: 'Standard' }}</span>
                            </div>
                            <span class="text-[10px] font-black uppercase px-2.5 py-1 rounded-full {{ $s->delivery_status === 'DELIVERED' ? 'bg-emerald-100 text-emerald-800' : 'bg-blue-100 text-blue-800' }}">
                                {{ $s->delivery_status }}
                            </span>
                        </div>

                        <div class="p-2.5 bg-white rounded-xl border border-neutral-200/80 flex items-center justify-between text-xs">
                            <div>
                                <span class="text-[10px] font-bold text-neutral-400 uppercase block">Courier Dispatch</span>
                                <span class="font-bold text-neutral-800">{{ $s->courier_provider }}</span>
                                @if($s->awb_number)
                                    <span class="font-mono text-neutral-600 ml-1 font-semibold">({{ $s->awb_number }})</span>
                                @endif
                            </div>
                            <a
                                href="https://wa.me/{{ preg_replace('/[^0-9]/', '', $customer->primary_phone ?: '') }}?text={{ urlencode('Hi ' . ($customer->primary_contact_person ?: 'Sir') . ', your evaluation sample of ' . ($s->product?->product_name ?? 'product') . ' (' . $s->quantity . ' ' . $s->uom . ') was dispatched via ' . $s->courier_provider . ' (AWB: ' . ($s->awb_number ?: 'N/A') . '). Please let us know once received!') }}"
                                target="_blank"
                                class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 text-[11px] font-bold"
                            >
                                💬 WhatsApp AWB
                            </a>
                        </div>

                        <div class="p-2.5 bg-amber-50/70 rounded-xl border border-amber-200/60 text-xs space-y-1">
                            <span class="font-bold text-amber-900 block text-[11px]">👉 Next Action:</span>
                            <p class="text-neutral-700 font-medium">{{ $s->next_action ?: 'Follow up on sensory and lab evaluation' }}</p>
                        </div>
                    </div>
                @empty
                    <div class="col-span-2 p-8 text-center bg-[#F5F6F8] rounded-2xl border border-dashed border-neutral-200 text-neutral-400 text-xs">
                        No evaluation samples dispatched yet. Click "Dispatch New Sample" above.
                    </div>
                @endforelse
            </div>
        </div>

        <!-- 9. DOCUMENTS TAB (Client Private Multi-File Vault + Existing Linked Docs) -->
        <div x-show="tab === 'documents'" class="space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="text-xs font-bold text-neutral-500 font-mono uppercase">Vault Breakdown:</span>
                    <span class="px-3 py-1 rounded-full text-xs font-bold bg-amber-50 text-amber-800 border border-amber-200 font-mono">
                        Client Docs: {{ $customer->documents->where('document_type', 'CLIENT_DOC')->count() }}
                    </span>
                    <span class="px-3 py-1 rounded-full text-xs font-bold bg-blue-50 text-blue-800 border border-blue-200 font-mono">
                        POs: {{ $customer->documents->where('document_type', 'PO')->count() }}
                    </span>
                    <span class="px-3 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-200 font-mono">
                        Invoices: {{ $customer->documents->where('document_type', 'INVOICE')->count() }}
                    </span>
                    <span class="px-3 py-1 rounded-full text-xs font-bold bg-purple-50 text-purple-800 border border-purple-200 font-mono">
                        LRs: {{ $customer->documents->where('document_type', 'LR')->count() }}
                    </span>
                </div>

                @can('manageDocuments', $customer)
                    <button
                        type="button"
                        @click="isDocUploadOpen = !isDocUploadOpen"
                        class="px-4 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer shrink-0"
                    >
                        + Upload Client Documents
                    </button>
                @endcan
            </div>

            <!-- Multi-File Client Document Upload Form -->
            @can('manageDocuments', $customer)
                <form
                    x-show="isDocUploadOpen"
                    x-cloak
                    action="{{ route('customers.documents.store', $customer) }}"
                    method="POST"
                    enctype="multipart/form-data"
                    class="p-4 sm:p-5 bg-[#FAFAFA] rounded-2xl border border-neutral-200/80 space-y-4 text-xs"
                >
                    @csrf
                    <div class="flex items-center justify-between">
                        <div>
                            <h4 class="font-extrabold text-sm text-neutral-900 font-display">Upload Private Client Documents</h4>
                            <p class="text-[11px] text-neutral-500">Allowed: PDF, JPG, PNG, WebP, DOC, DOCX, XLS, XLSX, CSV, TXT (max 10 MB per file). Stored privately.</p>
                        </div>
                        <button type="button" @click="isDocUploadOpen = false" class="text-neutral-400 hover:text-neutral-700 cursor-pointer">✕</button>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Document Title / Label</label>
                            <input type="text" name="title" placeholder="e.g. NDA, GST Certificate, Quality Spec" class="w-full px-3 py-2 bg-white border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Category</label>
                            <select name="document_type" class="w-full px-3 py-2 bg-white border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="CLIENT_DOC" selected>Client Private Document</option>
                                <option value="PO">Purchase Order</option>
                                <option value="OTHER">Other Compliance / Agreement</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Document Date</label>
                            <input type="date" name="document_date" value="{{ now()->format('Y-m-d') }}" class="w-full px-3 py-2 bg-white border border-neutral-300 rounded-xl font-mono focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Select Files (Multi-file supported) <span class="text-rose-500">*</span></label>
                        <input type="file" name="files[]" multiple required accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.csv,.txt" class="w-full px-3 py-2 bg-white border border-neutral-300 rounded-xl text-xs file:mr-3 file:py-1 file:px-3 file:rounded-full file:border-0 file:text-xs file:font-bold file:bg-[#091315] file:text-[#D7FF53] cursor-pointer">
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Notes</label>
                        <input type="text" name="notes" placeholder="Optional remarks or validity notes" class="w-full px-3 py-2 bg-white border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                    </div>

                    <div class="flex justify-end gap-2">
                        <button type="button" @click="isDocUploadOpen = false" class="px-4 py-2 rounded-full font-bold text-neutral-600 hover:bg-neutral-200/70 cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 rounded-full font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] cursor-pointer">
                            Upload to Private Vault
                        </button>
                    </div>
                </form>
            @endcan

            <!-- Documents List -->
            @if($customer->documents->isEmpty())
                <div class="p-8 text-center bg-white rounded-3xl border border-neutral-200/60 shadow-2xs space-y-2">
                    <div class="w-10 h-10 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center mx-auto text-lg">📁</div>
                    <p class="font-extrabold text-sm text-neutral-800">No Documents Found</p>
                    <p class="text-xs text-neutral-400">Zero documents uploaded for {{ $customer->company_name }} yet.</p>
                </div>
            @else
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    @foreach($customer->documents as $doc)
                        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 space-y-3 shadow-2xs hover:shadow-xs transition-shadow flex flex-col justify-between">
                            <div class="space-y-2.5">
                                <div class="flex items-start justify-between gap-2">
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold border {{ $doc->type_badge_color }}">
                                        {{ $doc->type_label }}
                                    </span>
                                    <div class="flex items-center gap-1.5">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold bg-[#F5F6F8] text-neutral-700">
                                            v{{ $doc->current_version }}
                                        </span>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold uppercase {{ $doc->status === 'PAID' ? 'bg-emerald-50 text-emerald-700' : ($doc->status === 'OVERDUE' ? 'bg-rose-50 text-rose-700' : 'bg-[#F5F6F8] text-neutral-700') }}">
                                            {{ $doc->status }}
                                        </span>
                                    </div>
                                </div>

                                <div>
                                    <a href="{{ route('documents.preview', $doc) }}" target="_blank" class="font-extrabold text-sm text-neutral-900 font-display hover:underline block truncate" title="{{ $doc->title ?: $doc->document_number }}">
                                        {{ $doc->title ?: $doc->document_number }}
                                    </a>
                                    <span class="text-[10px] text-neutral-500 font-mono block truncate">{{ $doc->activeVersion?->file_name ?? 'Document File' }}</span>
                                </div>

                                <div class="p-2.5 bg-[#F5F6F8] rounded-xl border border-neutral-200/60 space-y-1 text-xs">
                                    <div class="flex items-center justify-between">
                                        <span class="text-[10px] uppercase font-bold text-neutral-400">Upload Date</span>
                                        <span class="font-mono font-medium text-neutral-700">{{ ($doc->document_date ?? $doc->created_at)?->format('d M Y') ?? '—' }}</span>
                                    </div>
                                    <div class="flex items-center justify-between">
                                        <span class="text-[10px] uppercase font-bold text-neutral-400">File Type / Size</span>
                                        <span class="font-mono font-medium text-neutral-700 truncate max-w-[160px]">
                                            {{ strtoupper(pathinfo((string) ($doc->activeVersion?->file_name ?? ''), PATHINFO_EXTENSION) ?: 'FILE') }} · {{ $doc->activeVersion?->formatted_file_size ?? '0 B' }}
                                        </span>
                                    </div>
                                    @if((float) $doc->total_amount > 0)
                                        <div class="flex items-center justify-between">
                                            <span class="text-[10px] uppercase font-bold text-neutral-400">Amount</span>
                                            <span class="font-black font-display text-neutral-900">{{ formatINR($doc->total_amount) }}</span>
                                        </div>
                                    @endif
                                </div>

                                <!-- Connected Transaction -->
                                <div class="flex items-center gap-1 flex-wrap">
                                    @if($doc->salesOrder)
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-mono font-bold bg-blue-50 text-blue-700 border border-blue-200">
                                            SO: {{ $doc->salesOrder->order_number }}
                                        </span>
                                    @endif
                                    @if($doc->commercialShipment)
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-mono font-bold bg-amber-50 text-amber-800 border border-amber-200">
                                            LR: {{ $doc->commercialShipment->lr_number }}
                                        </span>
                                    @endif
                                    @if($doc->invoice)
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-mono font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
                                            INV: {{ $doc->invoice->invoice_number }}
                                        </span>
                                    @endif
                                    @if(!$doc->salesOrder && !$doc->commercialShipment && !$doc->invoice)
                                        <span class="text-neutral-400 italic text-[10px]">Private Client Vault</span>
                                    @endif
                                </div>
                            </div>

                            <div class="pt-3 border-t border-neutral-100 flex items-center justify-between gap-1.5">
                                <div>
                                    @can('delete', $doc)
                                        <form action="{{ route('documents.destroy', $doc) }}" method="POST" onsubmit="return confirm('Delete document {{ addslashes($doc->title ?: $doc->document_number) }}?');">
                                            @csrf
                                            <button type="submit" class="px-2.5 py-1 rounded-full text-[11px] font-bold text-rose-700 bg-rose-50 hover:bg-rose-100 border border-rose-200 transition-colors cursor-pointer">
                                                🗑️ Delete
                                            </button>
                                        </form>
                                    @endcan
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <a href="{{ route('documents.preview', $doc) }}" target="_blank" class="px-3 py-1 rounded-full text-[11px] font-bold bg-[#091315] text-[#D7FF53] hover:bg-black transition-all">
                                        Preview
                                    </a>
                                    <a href="{{ route('documents.download', $doc) }}" class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-[#F5F6F8] text-neutral-700 hover:bg-neutral-200 border border-neutral-200/80 transition-all" title="Download">
                                        📥 Download
                                    </a>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </div>

    <!-- Client Logo Upload Modal -->
    @can('manageDocuments', $customer)
    <template x-teleport="body">
        <div x-show="isLogoModalOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isLogoModalOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-md overflow-hidden text-xs flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between">
                    <div>
                        <h3 class="font-extrabold text-sm font-display">Manage Client Logo</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono">{{ $customer->company_name }}</p>
                    </div>
                    <button type="button" @click="isLogoModalOpen = false" class="text-neutral-400 hover:text-white cursor-pointer">✕</button>
                </div>

                <form action="{{ route('customers.logo.update', $customer) }}" method="POST" enctype="multipart/form-data" class="p-5 space-y-4">
                    @csrf
                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Upload Logo Image (JPEG, PNG, WebP, GIF · Max 2 MB)</label>
                        <input type="file" name="logo" accept="image/jpeg,image/png,image/webp,image/gif" class="w-full px-3 py-2 border border-neutral-300 rounded-xl bg-[#F5F6F8] text-xs file:mr-3 file:py-1 file:px-3 file:rounded-full file:border-0 file:text-xs file:font-bold file:bg-[#091315] file:text-[#D7FF53] cursor-pointer">
                    </div>

                    <div class="flex items-center justify-between pt-3 border-t border-neutral-100 gap-2">
                        @if(!empty($customer->logo_path))
                            <button type="submit" name="remove_logo" value="1" class="px-3.5 py-2 rounded-full text-xs font-bold text-rose-700 bg-rose-50 hover:bg-rose-100 border border-rose-200 cursor-pointer">
                                Remove Current Logo
                            </button>
                        @else
                            <span></span>
                        @endif
                        <div class="flex items-center gap-2">
                            <button type="button" @click="isLogoModalOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                            <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full border border-[#c8f043] cursor-pointer">
                                Save Logo
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </template>
    @endcan

    <!-- WhatsApp Dialog -->
    <template x-teleport="body">
        <div x-show="whatsappOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="whatsappOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg max-h-[92vh] overflow-hidden text-xs flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <span class="text-lg">💬</span>
                        <div>
                            <h3 class="font-extrabold text-sm font-display">WhatsApp Follow-Up</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">{{ $customer->primary_contact_person ?: $customer->company_name }}</p>
                        </div>
                    </div>
                    <button type="button" @click="whatsappOpen = false" class="text-neutral-400 hover:text-white cursor-pointer">✕</button>
                </div>
                <div class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1 touch-scroll">
                    <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 text-neutral-800">
                        <span class="font-bold">Context:</span> Net Outstanding <span class="font-bold text-neutral-900">{{ formatINR($netOutstanding) }}</span>
                    </div>
                    <textarea rows="4" class="w-full p-3.5 border border-neutral-300 rounded-2xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden font-sans leading-relaxed text-xs" x-model="msg"></textarea>
                    <div class="flex justify-end gap-2 pt-2 border-t border-neutral-100">
                        <button type="button" @click="whatsappOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <a
                            :href="'https://wa.me/{{ preg_replace('/[^0-9]/', '', $customer->primary_phone ?: '') }}?text=' + encodeURIComponent(msg)"
                            target="_blank"
                            @click="whatsappOpen = false"
                            class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs cursor-pointer inline-flex items-center gap-1.5 border border-[#c8f043]"
                        >
                            <span>🚀 Launch WhatsApp</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </template>

    <!-- Generate Quotation Modal -->
    <template x-teleport="body">
        <div x-show="isQuoteModalOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isQuoteModalOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-2xl overflow-hidden text-xs flex flex-col max-h-[92vh]">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <span class="text-lg">📄</span>
                        <div>
                            <h3 class="font-extrabold text-sm font-display">Generate Formal Quotation / Proforma</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">For {{ $customer->company_name }}</p>
                        </div>
                    </div>
                    <button type="button" @click="isQuoteModalOpen = false" class="text-neutral-400 hover:text-white text-base cursor-pointer">✕</button>
                </div>

                <form action="{{ route('quotations.store') }}" method="POST" class="p-4 sm:p-6 space-y-4 overflow-y-auto flex-1 touch-scroll" x-data="{ items: [{ product_id: '{{ $products->first()?->id ?? '' }}', quantity: 5000, rate: 280, packaging: '25 KG Bag / Carton' }] }">
                    @csrf
                    <input type="hidden" name="recipient_company" value="{{ $customer->company_name }}">
                    <input type="hidden" name="recipient_name" value="{{ $customer->primary_contact_person }}">
                    <input type="hidden" name="recipient_phone" value="{{ $customer->primary_phone }}">
                    <input type="hidden" name="recipient_email" value="{{ $customer->primary_email }}">

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Payment Terms</label>
                            <select name="payment_terms" class="w-full px-3 py-2 border border-neutral-300 rounded-xl bg-white focus:ring-2 focus:ring-[#091315]">
                                <option value="30 Days Credit" selected>30 Days Credit</option>
                                <option value="100% Advance">100% Advance</option>
                                <option value="50% Advance, 50% Against Bilty">50% Adv, 50% Against Bilty</option>
                                <option value="15 Days Credit">15 Days Credit</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight Terms</label>
                            <select name="freight_terms" class="w-full px-3 py-2 border border-neutral-300 rounded-xl bg-white focus:ring-2 focus:ring-[#091315]">
                                <option value="FOR Destination (Paid)" selected>FOR Destination (Paid)</option>
                                <option value="Ex-Factory (To-Pay)">Ex-Factory (To-Pay)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Validity (Days)</label>
                            <input type="number" name="validity_days" value="7" class="w-full px-3 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315]">
                        </div>
                    </div>

                    <div class="space-y-3">
                        <div class="flex items-center justify-between">
                            <h4 class="font-bold text-neutral-800">Quotation Line Items</h4>
                            <button type="button" @click="items.push({ product_id: '{{ $products->first()?->id ?? '' }}', quantity: 5000, rate: 280, packaging: '25 KG Bag' })" class="text-[11px] font-bold text-neutral-900 bg-[#D7FF53] px-3 py-1 rounded-full cursor-pointer hover:bg-[#c8f043]">
                                + Add Another Product
                            </button>
                        </div>

                        <template x-for="(item, idx) in items" :key="idx">
                            <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-2">
                                <div class="grid grid-cols-1 sm:grid-cols-4 gap-2.5">
                                    <div class="sm:col-span-2">
                                        <label class="block font-bold text-neutral-600 mb-1 text-[11px]">Product</label>
                                        <select :name="'items[' + idx + '][product_id]'" x-model="item.product_id" class="w-full px-2.5 py-1.5 border border-neutral-300 rounded-xl bg-white text-xs focus:ring-2 focus:ring-[#091315]">
                                            @foreach($products as $p)
                                                <option value="{{ $p->id }}">{{ $p->product_name }} ({{ $p->category?->name ?? 'General' }})</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block font-bold text-neutral-600 mb-1 text-[11px]">Quantity</label>
                                        <input type="number" :name="'items[' + idx + '][quantity]'" x-model="item.quantity" class="w-full px-2.5 py-1.5 border border-neutral-300 rounded-xl bg-white text-xs font-bold focus:ring-2 focus:ring-[#091315]">
                                    </div>
                                    <div>
                                        <label class="block font-bold text-neutral-600 mb-1 text-[11px]">Rate (₹)</label>
                                        <input type="number" :name="'items[' + idx + '][rate]'" x-model="item.rate" class="w-full px-2.5 py-1.5 border border-neutral-300 rounded-xl bg-white text-xs font-bold focus:ring-2 focus:ring-[#091315]">
                                    </div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="pt-4 border-t border-neutral-100 flex justify-end gap-2 shrink-0">
                        <button type="button" @click="isQuoteModalOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs cursor-pointer flex items-center gap-1.5 border border-[#c8f043]">
                            <span>📄 Generate Official Quotation</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Dispatch Sample Modal -->
    <template x-teleport="body">
        <div x-show="isSampleModalOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isSampleModalOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg overflow-hidden text-xs flex flex-col max-h-[92vh]">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <span class="text-lg">🧪</span>
                        <div>
                            <h3 class="font-extrabold text-sm font-display">Dispatch Evaluation Sample</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">For {{ $customer->company_name }}</p>
                        </div>
                    </div>
                    <button type="button" @click="isSampleModalOpen = false" class="text-neutral-400 hover:text-white text-base cursor-pointer">✕</button>
                </div>

                <form action="{{ route('samples.store') }}" method="POST" class="p-4 sm:p-6 space-y-4 overflow-y-auto flex-1 touch-scroll">
                    @csrf
                    <input type="hidden" name="customer_id" value="{{ $customer->id }}">
                    <input type="hidden" name="recipient_name" value="{{ $customer->primary_contact_person }}">

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Product Grade <span class="text-rose-500">*</span></label>
                        <select name="product_id" class="w-full px-3 py-2 border border-neutral-300 rounded-xl bg-white focus:ring-2 focus:ring-[#091315]" required>
                            @foreach($products as $p)
                                <option value="{{ $p->id }}">{{ $p->product_name }} ({{ $p->category?->name ?? 'General' }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Quantity</label>
                            <input type="number" step="0.1" name="quantity" value="0.5" class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315]" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Unit of Measurement</label>
                            <select name="uom" class="w-full px-3 py-2 border border-neutral-300 rounded-xl bg-white focus:ring-2 focus:ring-[#091315]">
                                <option value="KG" selected>KG (Kilograms)</option>
                                <option value="Grams">Grams (g)</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Courier Partner</label>
                            <select name="courier_provider" class="w-full px-3 py-2 border border-neutral-300 rounded-xl bg-white focus:ring-2 focus:ring-[#091315]">
                                <option value="DTDC Express" selected>DTDC Express</option>
                                <option value="Trackon Courier">Trackon Courier</option>
                                <option value="Professional Courier">Professional Courier</option>
                                <option value="Blue Dart Express">Blue Dart Express</option>
                                <option value="Direct Factory Handover">Direct Factory Handover</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Courier AWB #</label>
                            <input type="text" name="awb_number" placeholder="e.g. DTDC-123456" class="w-full px-3 py-2 border border-neutral-300 rounded-xl font-mono focus:ring-2 focus:ring-[#091315]">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Scheduled Next Action <span class="text-rose-500">*</span></label>
                        <input type="text" name="next_action" value="Call buyer for sample delivery confirmation & sensory trial feedback" class="w-full px-3 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315]" required>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Sample Remarks</label>
                        <textarea name="remarks" rows="2" placeholder="Sample trial notes..." class="w-full px-3 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315]"></textarea>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2 shrink-0">
                        <button type="button" @click="isSampleModalOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs cursor-pointer flex items-center gap-1.5 border border-[#c8f043]">
                            <span>🚀 Dispatch Sample</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Edit Customer & Credit Terms Modal -->
    @can('update', $customer)
    <template x-teleport="body">
        <div x-show="isEditCustomerOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isEditCustomerOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg overflow-hidden flex flex-col text-xs max-h-[92vh]" x-data="{ creditDays: {{ (int)($customer->payment_terms_days ?? 30) }} }">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center text-lg font-bold">
                            ✏️
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Edit Customer Profile &amp; Terms</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">{{ $customer->customer_code }} · {{ $customer->company_name }}</p>
                        </div>
                    </div>
                    <button type="button" @click="isEditCustomerOpen = false" class="text-neutral-400 hover:text-white text-base cursor-pointer">✕</button>
                </div>

                <form action="{{ route('customers.update', $customer) }}" method="POST" class="p-4 sm:p-5 space-y-3.5 text-xs overflow-y-auto flex-1">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Company / Billing Name *</label>
                            <input type="text" name="company_name" value="{{ old('company_name', $customer->company_name) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Trade Name (Brand/Display)</label>
                            <input type="text" name="trade_name" value="{{ old('trade_name', $customer->trade_name) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GSTIN Number</label>
                            <input type="text" name="gst_number" value="{{ old('gst_number', $customer->gst_number) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-mono uppercase focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Relationship Stage</label>
                            <select name="stage" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl bg-white font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="ACTIVE" {{ $customer->stage === 'ACTIVE' ? 'selected' : '' }}>Active Account</option>
                                <option value="FIRST_ORDER" {{ $customer->stage === 'FIRST_ORDER' ? 'selected' : '' }}>First Order</option>
                                <option value="DORMANT" {{ $customer->stage === 'DORMANT' ? 'selected' : '' }}>Dormant</option>
                                <option value="LEAD" {{ $customer->stage === 'LEAD' ? 'selected' : '' }}>Lead / Prospect</option>
                                <option value="CHURN_RISK" {{ $customer->stage === 'CHURN_RISK' ? 'selected' : '' }}>Churn Risk</option>
                            </select>
                        </div>
                    </div>

                    @if(auth()->user()?->isAdmin() && $tenantUsers->isNotEmpty())
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Assigned Salesperson</label>
                            <select name="salesperson_id" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl bg-white font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                @foreach($tenantUsers as $u)
                                    <option value="{{ $u->id }}" {{ (int) old('salesperson_id', $customer->salesperson_id) === (int) $u->id ? 'selected' : '' }}>
                                        {{ $u->name }} ({{ strtoupper($u->role ?? 'USER') }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <div class="p-3.5 bg-neutral-50 rounded-2xl border border-neutral-200 space-y-2">
                        <div class="flex items-center justify-between">
                            <label class="block font-bold text-neutral-800">
                                <span>📅 Agreed Payment Terms (Credit Days) *</span>
                            </label>
                            <span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800" x-text="creditDays == 0 ? '⚡ 100% Advance / Immediate' : creditDays + ' Days Credit Period'"></span>
                        </div>
                        <input type="number" min="0" max="365" name="payment_terms_days" x-model="creditDays" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-bold text-sm bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        <p class="text-[11px] text-neutral-500">Invoices generated for this client will auto-calculate their Due Date as <b>Invoice Date + <span x-text="creditDays"></span> days</b>.</p>

                        <div class="flex items-center gap-1.5 pt-1 overflow-x-auto">
                            <button type="button" @click="creditDays = 0" class="px-2 py-1 rounded-lg text-[10px] font-bold border transition-colors cursor-pointer" :class="creditDays == 0 ? 'bg-[#091315] text-[#D7FF53] border-black' : 'bg-white hover:bg-neutral-100 text-neutral-700 border-neutral-200'">0D (Advance)</button>
                            <button type="button" @click="creditDays = 15" class="px-2 py-1 rounded-lg text-[10px] font-bold border transition-colors cursor-pointer" :class="creditDays == 15 ? 'bg-[#091315] text-[#D7FF53] border-black' : 'bg-white hover:bg-neutral-100 text-neutral-700 border-neutral-200'">15 Days</button>
                            <button type="button" @click="creditDays = 30" class="px-2 py-1 rounded-lg text-[10px] font-bold border transition-colors cursor-pointer" :class="creditDays == 30 ? 'bg-[#091315] text-[#D7FF53] border-black' : 'bg-white hover:bg-neutral-100 text-neutral-700 border-neutral-200'">30 Days</button>
                            <button type="button" @click="creditDays = 45" class="px-2 py-1 rounded-lg text-[10px] font-bold border transition-colors cursor-pointer" :class="creditDays == 45 ? 'bg-[#091315] text-[#D7FF53] border-black' : 'bg-white hover:bg-neutral-100 text-neutral-700 border-neutral-200'">45 Days</button>
                            <button type="button" @click="creditDays = 60" class="px-2 py-1 rounded-lg text-[10px] font-bold border transition-colors cursor-pointer" :class="creditDays == 60 ? 'bg-[#091315] text-[#D7FF53] border-black' : 'bg-white hover:bg-neutral-100 text-neutral-700 border-neutral-200'">60 Days</button>
                            <button type="button" @click="creditDays = 90" class="px-2 py-1 rounded-lg text-[10px] font-bold border transition-colors cursor-pointer" :class="creditDays == 90 ? 'bg-[#091315] text-[#D7FF53] border-black' : 'bg-white hover:bg-neutral-100 text-neutral-700 border-neutral-200'">90 Days</button>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Contact Person</label>
                            <input type="text" name="primary_contact_person" value="{{ old('primary_contact_person', $customer->primary_contact_person) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone / WhatsApp</label>
                            <input type="text" name="primary_phone" value="{{ old('primary_phone', $customer->primary_phone) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="primary_email" value="{{ old('primary_email', $customer->primary_email) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">City</label>
                            <input type="text" name="city" value="{{ old('city', $customer->city) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">State</label>
                            <input type="text" name="state" value="{{ old('state', $customer->state) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2 shrink-0">
                        <button type="button" @click="isEditCustomerOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs cursor-pointer flex items-center gap-1.5 border border-[#c8f043]">
                            <span>✓ Save Changes</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>
    @endcan
</div>

<script>
    (function () {
        const chartPayload = @json($chartData);

        function destroyIfExists(canvas) {
            if (!canvas || typeof Chart === 'undefined') return;
            const existing = Chart.getChart(canvas);
            if (existing) existing.destroy();
        }

        function initCustomerCharts() {
            if (typeof Chart === 'undefined') return;

            // 1. Monthly Sales Trend
            const cSales = document.getElementById('chartMonthlySales');
            if (cSales) {
                destroyIfExists(cSales);
                new Chart(cSales, {
                    type: 'bar',
                    data: {
                        labels: chartPayload.month_labels,
                        datasets: [{
                            label: 'Invoiced Sales (₹)',
                            data: chartPayload.monthly_sales,
                            backgroundColor: '#091315',
                            borderRadius: 6,
                        }]
                    },
                    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
                });
            }

            // 2. Monthly Quantity Trend
            const cQty = document.getElementById('chartMonthlyQty');
            if (cQty) {
                destroyIfExists(cQty);
                new Chart(cQty, {
                    type: 'line',
                    data: {
                        labels: chartPayload.month_labels,
                        datasets: [
                            {
                                label: 'Confirmed Ordered',
                                data: chartPayload.monthly_ordered_qty,
                                borderColor: '#091315',
                                backgroundColor: 'rgba(9, 19, 21, 0.1)',
                                tension: 0.3,
                                fill: false
                            },
                            {
                                label: 'Actual Supplied',
                                data: chartPayload.monthly_supplied_qty,
                                borderColor: '#10B981',
                                backgroundColor: 'rgba(16, 185, 129, 0.15)',
                                tension: 0.3,
                                fill: true
                            }
                        ]
                    },
                    options: { responsive: true, maintainAspectRatio: false }
                });
            }

            // 3. Yearly Sales Trend
            const cYear = document.getElementById('chartYearlySales');
            if (cYear) {
                destroyIfExists(cYear);
                new Chart(cYear, {
                    type: 'bar',
                    data: {
                        labels: chartPayload.yearly_labels.length ? chartPayload.yearly_labels : ['No Sales'],
                        datasets: [{
                            label: 'FY Sales (₹)',
                            data: chartPayload.yearly_sales.length ? chartPayload.yearly_sales : [0],
                            backgroundColor: '#D7FF53',
                            borderColor: '#091315',
                            borderWidth: 1,
                            borderRadius: 6,
                        }]
                    },
                    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
                });
            }

            // 4. Product-wise Demand / Mix
            const cMix = document.getElementById('chartProductMix');
            if (cMix) {
                destroyIfExists(cMix);
                new Chart(cMix, {
                    type: 'doughnut',
                    data: {
                        labels: chartPayload.product_mix_labels.length ? chartPayload.product_mix_labels : ['No Orders'],
                        datasets: [{
                            data: chartPayload.product_mix_values.length ? chartPayload.product_mix_values : [1],
                            backgroundColor: ['#091315', '#D7FF53', '#10B981', '#3B82F6', '#F59E0B', '#8B5CF6', '#EC4899', '#64748B'],
                        }]
                    },
                    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'right' } } }
                });
            }

            // 5. Outstanding Payment Trend
            const cOut = document.getElementById('chartOutstandingTrend');
            if (cOut) {
                destroyIfExists(cOut);
                new Chart(cOut, {
                    type: 'line',
                    data: {
                        labels: chartPayload.month_labels,
                        datasets: [
                            {
                                label: 'Monthly Billed (₹)',
                                data: chartPayload.monthly_billed,
                                borderColor: '#091315',
                                backgroundColor: 'rgba(9, 19, 21, 0.08)',
                                tension: 0.25,
                            },
                            {
                                label: 'Cash/Bank Collected (₹)',
                                data: chartPayload.monthly_collected,
                                borderColor: '#10B981',
                                backgroundColor: 'rgba(16, 185, 129, 0.1)',
                                tension: 0.25,
                            },
                            {
                                label: 'Month-End Net Receivable (₹)',
                                data: chartPayload.monthly_outstanding,
                                borderColor: '#E11D48',
                                backgroundColor: 'rgba(225, 29, 72, 0.08)',
                                borderDash: [4, 4],
                                tension: 0.25,
                            }
                        ]
                    },
                    options: { responsive: true, maintainAspectRatio: false }
                });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initCustomerCharts);
        } else {
            initCustomerCharts();
        }
        document.addEventListener('livewire:navigated', initCustomerCharts);
    })();
</script>
@endsection
