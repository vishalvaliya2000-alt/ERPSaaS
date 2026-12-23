@extends('layouts.app')

@section('title', 'Customers 360 & Ledger Directory')

@section('content')
<div class="space-y-6 pb-12" x-data="{ isAddCustomerOpen: {{ session('requires_duplicate_confirmation') || $errors->any() ? 'true' : 'false' }} }">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-600 border border-neutral-200/80 font-mono uppercase tracking-wider">Customers 360 Directory</span>
                <span class="text-xs text-neutral-300">·</span>
                <span class="text-xs text-neutral-500 font-medium">{{ $metrics['total_customers'] ?? $customers->total() }} Accounts</span>
            </div>
            <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Clients</h2>
            <p class="text-xs text-neutral-500 mt-1 max-w-2xl">
                Account-level order fulfillment, product-wise dispatches, receivables aging, due reminders, and financial ledger snapshots.
            </p>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            <a href="{{ route('excel.index') }}" class="px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all flex items-center gap-1.5">
                <span>📊</span>
                <span>Excel Export &amp; Reports</span>
            </a>
            @can('create', \App\Models\Customer::class)
                <button
                    type="button"
                    @click="isAddCustomerOpen = true"
                    class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer active:scale-95"
                >
                    <span>+</span>
                    <span>Add Customer</span>
                </button>
            @endcan
        </div>
    </div>

    <!-- Aggregate Quick Metrics -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 sm:p-5 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Total Accounts</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ number_format($metrics['total_customers'] ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 sm:p-5 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Total Lifetime Invoiced Revenue</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ formatINR($metrics['total_revenue'] ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 sm:p-5 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Total Outstanding Balance</span>
            <p class="text-xl font-black font-display mt-0.5 {{ ($metrics['total_outstanding'] ?? 0) > 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                {{ formatINR($metrics['total_outstanding'] ?? 0) }}
            </p>
        </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 shadow-2xs">
        <form method="GET" action="{{ route('customers.index') }}" class="flex flex-col lg:flex-row items-stretch lg:items-center justify-between gap-3 text-xs">
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-neutral-400">🔍</span>
                <input
                    type="text"
                    name="search"
                    value="{{ request('search', $search ?? '') }}"
                    placeholder="Search by legal name, trade name, code, GSTIN, city, email or contact..."
                    class="w-full pl-9 pr-8 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-medium text-neutral-800 placeholder-neutral-400 focus:bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden transition-all text-xs"
                >
                @if(request('search'))
                    <a href="{{ route('customers.index', request()->except('search', 'page')) }}" class="absolute inset-y-0 right-0 pr-3 flex items-center text-neutral-400 hover:text-neutral-700">✕</a>
                @endif
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <select name="stage" onchange="this.form.submit()" class="px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 text-xs focus:ring-2 focus:ring-[#091315] focus:outline-hidden cursor-pointer">
                    <option value="ALL" {{ request('stage') === 'ALL' || !request('stage') ? 'selected' : '' }}>Stage: All</option>
                    <option value="ACTIVE" {{ request('stage') === 'ACTIVE' ? 'selected' : '' }}>Stage: Active</option>
                    <option value="FIRST_ORDER" {{ request('stage') === 'FIRST_ORDER' ? 'selected' : '' }}>Stage: First Order</option>
                    <option value="DORMANT" {{ request('stage') === 'DORMANT' ? 'selected' : '' }}>Stage: Dormant</option>
                    <option value="LEAD" {{ request('stage') === 'LEAD' ? 'selected' : '' }}>Stage: Lead</option>
                    <option value="CHURN_RISK" {{ request('stage') === 'CHURN_RISK' ? 'selected' : '' }}>Stage: Churn Risk</option>
                </select>

                <select name="health_score" onchange="this.form.submit()" class="px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 text-xs focus:ring-2 focus:ring-[#091315] focus:outline-hidden cursor-pointer">
                    <option value="ALL" {{ request('health_score') === 'ALL' || !request('health_score') ? 'selected' : '' }}>Health: All</option>
                    <option value="HEALTHY" {{ request('health_score') === 'HEALTHY' ? 'selected' : '' }}>Health: Healthy</option>
                    <option value="NEEDS_ATTENTION" {{ request('health_score') === 'NEEDS_ATTENTION' ? 'selected' : '' }}>Health: Needs Attention</option>
                    <option value="AT_RISK" {{ request('health_score') === 'AT_RISK' ? 'selected' : '' }}>Health: At Risk</option>
                    <option value="DORMANT" {{ request('health_score') === 'DORMANT' ? 'selected' : '' }}>Health: Dormant</option>
                </select>

                <select name="sort" onchange="this.form.submit()" class="px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 text-xs focus:ring-2 focus:ring-[#091315] focus:outline-hidden cursor-pointer">
                    <option value="latest" {{ request('sort') === 'latest' || !request('sort') ? 'selected' : '' }}>Sort: Newest First</option>
                    <option value="oldest" {{ request('sort') === 'oldest' ? 'selected' : '' }}>Sort: Oldest First</option>
                    <option value="name_asc" {{ request('sort') === 'name_asc' ? 'selected' : '' }}>Sort: Name (A-Z)</option>
                    <option value="name_desc" {{ request('sort') === 'name_desc' ? 'selected' : '' }}>Sort: Name (Z-A)</option>
                    <option value="revenue_desc" {{ request('sort') === 'revenue_desc' ? 'selected' : '' }}>Sort: Highest Revenue</option>
                    <option value="outstanding_desc" {{ request('sort') === 'outstanding_desc' ? 'selected' : '' }}>Sort: Highest Outstanding</option>
                </select>

                <button type="submit" class="px-4 py-2 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black transition-all cursor-pointer">
                    Apply
                </button>

                @if(request('search') || (request('stage') && request('stage') !== 'ALL') || (request('health_score') && request('health_score') !== 'ALL') || request('sort'))
                    <a href="{{ route('customers.index') }}" class="px-3 py-2 rounded-xl text-xs font-semibold text-neutral-500 hover:text-neutral-800 hover:bg-neutral-100 transition-all">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- Responsive Horizontal Client Cards (Zero Table) -->
    @if($customers->isEmpty())
        <div class="p-12 text-center bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 shadow-2xs space-y-3">
            <div class="w-12 h-12 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center mx-auto text-xl">🏢</div>
            <h3 class="font-extrabold text-base text-neutral-900 font-display">No Client Accounts Found</h3>
            <p class="text-xs text-neutral-500 max-w-sm mx-auto">
                @if(request('search') || request('stage') || request('health_score'))
                    No customers match your search or filter criteria. Try resetting filters or adjusting search terms.
                @else
                    Start building your customer directory by adding your first B2B buyer account.
                @endif
            </p>
            <div class="pt-2">
                @if(request('search') || request('stage') || request('health_score'))
                    <a href="{{ route('customers.index') }}" class="px-4 py-2 rounded-full text-xs font-bold text-neutral-700 bg-neutral-100 hover:bg-neutral-200 transition-all inline-block">
                        Clear All Filters
                    </a>
                @else
                    @can('create', \App\Models\Customer::class)
                        <button type="button" @click="isAddCustomerOpen = true" class="px-5 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] transition-all cursor-pointer">
                            + Add First Customer
                        </button>
                    @endcan
                @endif
            </div>
        </div>
    @else
        <div class="space-y-4">
            @foreach($customers as $cust)
                @php
                    $summary = $cardSummaries[$cust->id] ?? [];
                    $healthBadge = getHealthBadge((string) ($cust->health_score ?? 'HEALTHY'));
                    $orderedQty = $summary['ordered_qty'] ?? 0;
                    $suppliedQty = $summary['supplied_qty'] ?? 0;
                    $pendingQty = $summary['pending_qty'] ?? 0;
                    $fulfillPct = $summary['fulfillment_pct'] ?? 100.0;
                    $productSummary = $summary['product_summary'] ?? collect();
                    $distinctUoms = $productSummary->pluck('uom')->filter()->unique()->values();
                    $aggUom = $distinctUoms->count() === 1 ? $distinctUoms->first() : 'KG';

                    $totalRevenue = $summary['total_revenue'] ?? 0;
                    $totalInvoiced = $summary['total_invoiced'] ?? 0;
                    $totalPaid = $summary['total_paid'] ?? 0;
                    $outstanding = $summary['outstanding'] ?? 0;
                    $overdueAmount = $summary['overdue_amount'] ?? 0;
                    $overdueCount = $summary['overdue_count'] ?? 0;
                    $nextDueInvoice = $summary['next_due_invoice'] ?? null;
                    $lastInvoice = $summary['last_invoice'] ?? null;
                    $paymentFollowups = $summary['pending_payment_followups'] ?? 0;
                    $pendingActions = $summary['pending_actions_count'] ?? 0;

                    $stageLabel = match(strtoupper((string) ($cust->stage ?? 'ACTIVE'))) {
                        'ACTIVE', 'REPEAT_CUSTOMER' => 'Active',
                        'FIRST_ORDER' => 'First Order',
                        'DORMANT' => 'Dormant',
                        'LEAD', 'TRIAL', 'QUOTED', 'NEGOTIATION' => 'Lead',
                        'CHURN_RISK' => 'Churn Risk',
                        default => ucwords(strtolower(str_replace('_', ' ', (string) $cust->stage))),
                    };

                    $nextDueRel = $nextDueInvoice ? formatRelativeDate($nextDueInvoice->due_date) : null;
                @endphp

                <article class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:border-neutral-400 transition-all space-y-4">
                    <!-- Top Horizontal Identity & Status Row -->
                    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-4 border-b border-neutral-100">
                        <div class="flex items-start sm:items-center gap-3.5 min-w-0">
                            <!-- Client Logo or Initials -->
                            @if(!empty($cust->logo_path))
                                <div class="w-12 h-12 sm:w-14 sm:h-14 rounded-2xl bg-[#F5F6F8] border border-neutral-200/80 overflow-hidden shrink-0 flex items-center justify-center shadow-2xs">
                                    <img
                                        src="{{ route('customers.logo', $cust) }}"
                                        alt="{{ $cust->company_name }} logo"
                                        class="w-full h-full object-contain p-1"
                                    >
                                </div>
                            @else
                                <div class="w-12 h-12 sm:w-14 sm:h-14 rounded-2xl bg-[#091315] text-[#D7FF53] font-black text-base sm:text-lg flex items-center justify-center shadow-xs shrink-0 border border-neutral-800 font-display">
                                    {{ strtoupper(substr($cust->company_name, 0, 2)) }}
                                </div>
                            @endif

                            <!-- Client Name (ALWAYS visible) & Metadata -->
                            <div class="min-w-0 space-y-1">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <a href="{{ route('customers.show', $cust) }}" class="font-black text-base sm:text-lg text-neutral-900 hover:text-[#091315] hover:underline font-display transition-colors truncate">
                                        {{ $cust->company_name }}
                                    </a>
                                    @if(!empty($cust->trade_name) && $cust->trade_name !== $cust->company_name)
                                        <span class="text-xs font-semibold text-neutral-500">({{ $cust->trade_name }})</span>
                                    @endif
                                    <span class="text-[10px] font-mono font-bold px-2 py-0.5 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80">
                                        {{ $cust->customer_code }}
                                    </span>
                                </div>
                                <div class="flex items-center gap-2.5 flex-wrap text-xs text-neutral-500 font-medium">
                                    <span>📍 {{ $cust->city ? $cust->city . ', ' : '' }}{{ $cust->state ?? 'India' }}</span>
                                    <span class="text-neutral-300">·</span>
                                    <span>GSTIN: <b class="font-mono text-neutral-700">{{ $cust->gst_number ?? 'Unregistered' }}</b></span>
                                    <span class="text-neutral-300">·</span>
                                    <span>Terms: <b class="text-neutral-700">{{ $cust->payment_terms_days }}d Credit</b></span>
                                    @if($cust->salesperson)
                                        <span class="text-neutral-300">·</span>
                                        <span>Owner: <b class="text-neutral-700">{{ $cust->salesperson->name }}</b></span>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- Health, Stage & Quick Actions -->
                        <div class="flex items-center gap-2 flex-wrap shrink-0">
                            <span class="text-[11px] font-bold px-2.5 py-1 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80 font-mono">
                                {{ $stageLabel }}
                            </span>
                            <span class="text-[11px] font-bold px-3 py-1 rounded-full border flex items-center gap-1.5 font-mono {{ $healthBadge['bg'] }}">
                                <span class="w-2 h-2 rounded-full {{ $healthBadge['dot'] }}"></span>
                                {{ $healthBadge['label'] }}
                            </span>
                            <a href="{{ route('customers.ledger', $cust) }}" class="px-3.5 py-2 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-200/70 border border-neutral-200/80 transition-all">
                                📒 Ledger
                            </a>
                            <a href="{{ route('customers.show', $cust) }}" class="flex items-center gap-1.5 px-4 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] transition-all shadow-2xs active:scale-95">
                                <span>360 Profile</span>
                                <span>→</span>
                            </a>
                        </div>
                    </div>

                    <!-- Middle Horizontal Grid: Contact | Quantities & Product Mix | Financial Receivables & Reminders -->
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">

                        <!-- Col 1: Contact Details (3 cols) -->
                        <div class="lg:col-span-3 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-2 text-xs">
                            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Contact Details</span>
                            <div>
                                <span class="font-bold text-neutral-900 block truncate">{{ $cust->primary_contact_person ?: 'Primary Contact Pending' }}</span>
                                <span class="text-[11px] text-neutral-600 font-mono block mt-0.5">📞 {{ $cust->primary_phone ?: '—' }}</span>
                                <span class="text-[11px] text-neutral-600 block truncate mt-0.5" title="{{ $cust->primary_email }}">✉️ {{ $cust->primary_email ?: '—' }}</span>
                            </div>
                            <div class="pt-2 border-t border-neutral-200/60 flex items-center justify-between text-[11px]">
                                <span class="text-neutral-500 font-medium">Confirmed POs</span>
                                <span class="font-mono font-bold text-neutral-900">{{ $cust->salesOrders->count() }} Orders</span>
                            </div>
                        </div>

                        <!-- Col 2: Order Fulfillment & Product-Wise Quantities (4 cols) -->
                        <div class="lg:col-span-4 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-2.5 text-xs">
                            <div class="flex items-center justify-between">
                                <span class="text-[10px] font-bold text-neutral-500 uppercase font-mono">Order vs Supply Quantities</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold {{ $pendingQty > 0 ? 'bg-amber-100 text-amber-800 border border-amber-200' : 'bg-emerald-100 text-emerald-800 border border-emerald-200' }}">
                                    {{ $fulfillPct }}% Supplied
                                </span>
                            </div>

                            <div class="grid grid-cols-3 gap-2 text-center">
                                <div class="bg-white p-2 rounded-xl border border-neutral-200/80">
                                    <span class="text-[9px] uppercase font-bold text-neutral-400 block font-mono">Ordered</span>
                                    <p class="font-black text-neutral-900 font-display text-xs mt-0.5">{{ number_format($orderedQty) }} <span class="text-[9px] font-normal text-neutral-400">{{ $aggUom }}</span></p>
                                </div>
                                <div class="bg-white p-2 rounded-xl border border-neutral-200/80">
                                    <span class="text-[9px] uppercase font-bold text-emerald-600 block font-mono">Supplied</span>
                                    <p class="font-black text-emerald-600 font-display text-xs mt-0.5">{{ number_format($suppliedQty) }} <span class="text-[9px] font-normal text-emerald-500">{{ $aggUom }}</span></p>
                                </div>
                                <div class="bg-white p-2 rounded-xl border border-neutral-200/80">
                                    <span class="text-[9px] uppercase font-bold {{ $pendingQty > 0 ? 'text-amber-600' : 'text-neutral-400' }} block font-mono">Pending</span>
                                    <p class="font-black {{ $pendingQty > 0 ? 'text-amber-600' : 'text-neutral-400' }} font-display text-xs mt-0.5">{{ number_format($pendingQty) }} <span class="text-[9px] font-normal text-neutral-400">{{ $aggUom }}</span></p>
                                </div>
                            </div>

                            <!-- Product-wise quantities breakdown -->
                            @if($productSummary->isNotEmpty())
                                <div class="space-y-1 pt-1">
                                    <span class="text-[9px] font-bold text-neutral-400 uppercase font-mono block">Product-Wise Breakdown</span>
                                    <div class="space-y-1 max-h-24 overflow-y-auto touch-scroll pr-0.5">
                                        @foreach($productSummary->take(4) as $pItem)
                                            @php $pUom = $pItem->uom ?: 'KG'; @endphp
                                            <div class="flex items-center justify-between gap-2 bg-white px-2.5 py-1.5 rounded-lg border border-neutral-200/70 text-[11px]">
                                                <span class="font-bold text-neutral-800 truncate">{{ $pItem->product_name }}</span>
                                                <span class="font-mono text-[10px] text-neutral-600 shrink-0">
                                                    Ord <b>{{ number_format($pItem->total_ordered) }}</b> · Sup <b class="text-emerald-700">{{ number_format($pItem->total_shipped) }}</b> · Pend <b class="{{ $pItem->total_pending > 0 ? 'text-amber-700' : 'text-neutral-400' }}">{{ number_format($pItem->total_pending) }}</b> {{ $pUom }}
                                                </span>
                                            </div>
                                        @endforeach
                                        @if($productSummary->count() > 4)
                                            <p class="text-[10px] font-mono text-neutral-400 px-1">+{{ $productSummary->count() - 4 }} more products on 360 profile</p>
                                        @endif
                                    </div>
                                </div>
                            @else
                                <p class="text-[11px] text-neutral-400 italic pt-1">No confirmed product orders yet.</p>
                            @endif
                        </div>

                        <!-- Col 3: Billing, Paid, Outstanding, Overdue, Next Due & Last Invoice (5 cols) -->
                        <div class="lg:col-span-5 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-2.5 text-xs">
                            <span class="text-[10px] font-bold text-neutral-500 uppercase font-mono block">Invoiced · Paid · Receivables &amp; Due Reminders</span>

                            <!-- Revenue vs Invoiced vs Paid vs Outstanding -->
                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-center">
                                <div class="bg-white p-2 rounded-xl border border-neutral-200/80">
                                    <span class="text-[9px] uppercase font-bold text-neutral-400 block font-mono">Total Revenue</span>
                                    <p class="font-black text-neutral-900 font-display text-xs mt-0.5 truncate">{{ formatINR($totalRevenue) }}</p>
                                </div>
                                <div class="bg-white p-2 rounded-xl border border-neutral-200/80">
                                    <span class="text-[9px] uppercase font-bold text-emerald-700 block font-mono">Paid (Receipts)</span>
                                    <p class="font-black text-emerald-700 font-display text-xs mt-0.5 truncate">{{ formatINR($totalPaid) }}</p>
                                </div>
                                <div class="bg-white p-2 rounded-xl border border-neutral-200/80">
                                    <span class="text-[9px] uppercase font-bold {{ $outstanding > 0 ? 'text-rose-600' : 'text-emerald-600' }} block font-mono">Outstanding</span>
                                    <p class="font-black font-display text-xs mt-0.5 truncate {{ $outstanding > 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ formatINR($outstanding) }}</p>
                                </div>
                                <div class="bg-white p-2 rounded-xl border {{ $overdueAmount > 0 ? 'border-rose-200 bg-rose-50/40' : 'border-neutral-200/80' }}">
                                    <span class="text-[9px] uppercase font-bold {{ $overdueAmount > 0 ? 'text-rose-700' : 'text-neutral-400' }} block font-mono">Overdue ({{ $overdueCount }})</span>
                                    <p class="font-black font-display text-xs mt-0.5 truncate {{ $overdueAmount > 0 ? 'text-rose-700' : 'text-neutral-400' }}">{{ formatINR($overdueAmount) }}</p>
                                </div>
                            </div>

                            <!-- Next Due Date + Payment Due Reminders & Last Invoice -->
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                <div class="bg-white p-2.5 rounded-xl border border-neutral-200/80 space-y-1">
                                    <span class="text-[9px] uppercase font-bold text-neutral-400 font-mono block">Next Due &amp; Reminders</span>
                                    @if($nextDueInvoice)
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-mono font-bold text-neutral-900 text-[11px]">{{ $nextDueInvoice->due_date->format('d M Y') }}</span>
                                            <span class="px-1.5 py-0.5 rounded-full text-[9px] font-mono font-bold {{ $nextDueRel['isOverdue'] ? 'bg-rose-100 text-rose-800' : ($nextDueRel['isToday'] ? 'bg-amber-100 text-amber-800' : 'bg-neutral-100 text-neutral-700') }}">
                                                {{ $nextDueRel['text'] }}
                                            </span>
                                        </div>
                                        <p class="text-[10px] text-neutral-500 font-mono truncate">
                                            {{ $nextDueInvoice->invoice_number }} · Due {{ formatINR($nextDueInvoice->adjusted_balance_due) }}
                                        </p>
                                    @else
                                        <span class="text-[11px] font-bold text-emerald-700 block">✓ No unpaid due invoices</span>
                                    @endif
                                    @if($paymentFollowups > 0)
                                        <span class="inline-block text-[10px] font-bold text-amber-800 bg-amber-50 border border-amber-200 px-2 py-0.5 rounded-full">
                                            🔔 {{ $paymentFollowups }} Payment {{ Str::plural('Reminder', $paymentFollowups) }}
                                        </span>
                                    @endif
                                </div>

                                <div class="bg-white p-2.5 rounded-xl border border-neutral-200/80 space-y-1">
                                    <span class="text-[9px] uppercase font-bold text-neutral-400 font-mono block">Last Invoice</span>
                                    @if($lastInvoice)
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-mono font-bold text-neutral-900 text-[11px] truncate">{{ $lastInvoice->invoice_number }}</span>
                                            <span class="px-1.5 py-0.5 rounded-full text-[9px] font-mono font-bold uppercase {{ ($lastInvoice->status === 'PAID' || $lastInvoice->is_settled) ? 'bg-emerald-100 text-emerald-800' : ($lastInvoice->due_date && $lastInvoice->due_date->isPast() && $lastInvoice->adjusted_balance_due > 0 ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-800') }}">
                                                {{ $lastInvoice->is_settled ? 'PAID' : $lastInvoice->status }}
                                            </span>
                                        </div>
                                        <p class="text-[10px] text-neutral-600 font-mono">
                                            {{ $lastInvoice->invoice_date ? $lastInvoice->invoice_date->format('d M Y') : '—' }} · <b class="text-neutral-900">{{ formatINR($lastInvoice->total_amount) }}</b>
                                        </p>
                                    @else
                                        <span class="text-[11px] text-neutral-400 italic block">No invoices issued yet</span>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Footer Strip -->
                    <div class="pt-2 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs text-neutral-500">
                        <div class="flex items-center gap-3 flex-wrap">
                            <span class="font-medium">{{ $pendingActions }} pending {{ Str::plural('action', $pendingActions) }}</span>
                            @if($totalInvoiced > 0)
                                <span class="text-neutral-300">·</span>
                                <span class="font-mono text-[11px]">Billed across {{ $cust->invoices->count() }} {{ Str::plural('invoice', $cust->invoices->count()) }}: <b class="text-neutral-800">{{ formatINR($totalInvoiced) }}</b></span>
                            @endif
                        </div>

                        @if($cust->aiInsights->count() > 0)
                            <div class="px-3 py-1 rounded-full bg-[#F3FED4] border border-[#D7FF53] text-[#091315] text-[11px] font-bold truncate max-w-xl">
                                ⚡ {{ $cust->aiInsights->first()->summary }}
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>

        <!-- Unified Pagination -->
        <x-pagination :paginator="$customers" label="clients" />
    @endif

    <!-- Add Customer Modal -->
    @can('create', \App\Models\Customer::class)
    <template x-teleport="body">
        <div x-show="isAddCustomerOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isAddCustomerOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg overflow-hidden flex flex-col text-xs max-h-[92vh]">
                <!-- Modal Header -->
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center text-lg font-bold">
                            🏢
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Add New Customer Account</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Creates 360 profile, tax ledger &amp; automated tracking</p>
                        </div>
                    </div>
                    <button type="button" @click="isAddCustomerOpen = false" class="text-neutral-400 hover:text-white p-1 rounded-lg text-sm cursor-pointer">✕</button>
                </div>

                <form action="{{ route('customers.store') }}" method="POST" class="p-4 sm:p-5 space-y-3.5 text-xs overflow-y-auto flex-1">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-bold text-neutral-700">Customer Code</label>
                                <span class="text-[9px] font-mono font-extrabold uppercase px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200">Auto-Generated</span>
                            </div>
                            <input type="text" name="customer_code" value="{{ old('customer_code', $nextCustomerCode ?? '') }}" placeholder="Auto-Generated" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-mono font-bold bg-neutral-50/70 focus:bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                            <span class="text-[10px] text-neutral-400 font-mono mt-0.5 block">Pre-filled sequential ID (editable)</span>
                        </div>
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-bold text-neutral-700">GSTIN Number</label>
                                <span class="text-[10px] text-neutral-400 font-mono">15 Digits</span>
                            </div>
                            <input type="text" name="gst_number" value="{{ old('gst_number') }}" placeholder="24AAACR1234F1Z5" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-mono font-bold uppercase focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="block font-bold text-neutral-700">
                                Legal Name of Business <span class="text-rose-500">*</span>
                            </label>
                            <span class="text-[10px] text-neutral-400 font-mono">Registered Entity Name</span>
                        </div>
                        <input type="text" name="company_name" value="{{ old('company_name') }}" placeholder="e.g. Balaji Wafers Private Limited" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label class="block font-bold text-neutral-700">
                                Trade Name
                            </label>
                            <span class="text-[10px] text-neutral-400 font-mono">Brand / Operating Name</span>
                        </div>
                        <input type="text" name="trade_name" value="{{ old('trade_name') }}" placeholder="e.g. Balaji Wafers" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-medium focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Primary Contact</label>
                            <input type="text" name="primary_contact_person" value="{{ old('primary_contact_person') }}" placeholder="e.g. Rajesh Shah" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Mobile / WhatsApp</label>
                            <input type="text" name="primary_phone" value="{{ old('primary_phone') }}" placeholder="e.g. 9825012345" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="primary_email" value="{{ old('primary_email') }}" placeholder="purchases@client.com" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">City</label>
                            <input type="text" name="city" placeholder="e.g. Rajkot" value="{{ old('city') }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">State</label>
                            <input type="text" name="state" value="{{ old('state', 'Gujarat') }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Credit Terms (Days)</label>
                            <input type="number" min="0" max="365" name="payment_terms_days" value="{{ old('payment_terms_days', 30) }}" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden" placeholder="30">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Relationship Stage</label>
                            <select name="stage" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl bg-white font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="ACTIVE" selected>Active</option>
                                <option value="FIRST_ORDER">First Order</option>
                                <option value="LEAD">Lead / Prospect</option>
                                <option value="DORMANT">Dormant</option>
                                <option value="CHURN_RISK">Churn Risk</option>
                            </select>
                        </div>

                        @if(auth()->user()?->isAdmin() && $tenantUsers->isNotEmpty())
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Assigned Salesperson</label>
                                <select name="salesperson_id" class="w-full px-3.5 py-2 border border-neutral-300 rounded-xl bg-white font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                    @foreach($tenantUsers as $u)
                                        <option value="{{ $u->id }}" {{ (int) old('salesperson_id', auth()->id()) === (int) $u->id ? 'selected' : '' }}>
                                            {{ $u->name }} ({{ strtoupper($u->role ?? 'USER') }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </div>

                    @if(session('requires_duplicate_confirmation'))
                        <div class="p-3 bg-red-50 border border-red-200 rounded-xl">
                            <p class="text-red-700 font-bold mb-2">{{ session('error') }}</p>
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" name="confirm_duplicate" value="1" class="w-4 h-4 text-red-600 border-red-300 rounded focus:ring-red-500">
                                <span class="font-bold text-red-900">Confirm Duplicate: Create this record anyway</span>
                            </label>
                        </div>
                    @endif

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2 shrink-0">
                        <button type="button" @click="isAddCustomerOpen = false" class="px-4 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer text-xs">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs cursor-pointer border border-[#c8f043] text-xs active:scale-95 transition-all">
                            Create Customer Account
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>
    @endcan
</div>
@endsection
