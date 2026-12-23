@extends('layouts.app')

@section('title', 'Client Ledger — ' . $customer->company_name)

@section('content')
<div class="space-y-6 pb-12" x-data="{ period: '{{ $period }}' }">

    <!-- Breadcrumbs -->
    <div class="flex items-center gap-2 text-xs text-neutral-500 font-medium flex-wrap">
        <a href="{{ route('customers.index') }}" class="px-3 py-1 rounded-full bg-white hover:bg-neutral-100 text-neutral-700 font-bold border border-neutral-200/80 shadow-2xs transition-all flex items-center gap-1.5">
            <span>←</span>
            <span>Clients Directory</span>
        </a>
        <span class="text-neutral-300">/</span>
        <a href="{{ route('customers.show', $customer) }}" class="px-3 py-1 rounded-full bg-white hover:bg-neutral-100 text-neutral-700 font-bold border border-neutral-200/80 shadow-2xs transition-all">
            {{ $customer->company_name }}
        </a>
        <span class="text-neutral-300">/</span>
        <span class="text-neutral-900 font-bold font-display">Financial Ledger</span>
    </div>

    <!-- Header -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 lg:p-7 shadow-[0_2px_12px_rgba(0,0,0,0.02)] flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="flex items-center gap-4 min-w-0">
            @if(!empty($customer->logo_path))
                <div class="w-12 h-12 sm:w-14 sm:h-14 rounded-2xl bg-[#F5F6F8] border border-neutral-200/80 overflow-hidden shrink-0 flex items-center justify-center">
                    <img src="{{ route('customers.logo', $customer) }}" alt="{{ $customer->company_name }} logo" class="w-full h-full object-contain p-1">
                </div>
            @else
                <div class="w-12 h-12 sm:w-14 sm:h-14 rounded-2xl bg-[#091315] text-[#D7FF53] font-black text-lg flex items-center justify-center shrink-0 border border-neutral-800 font-display">
                    {{ strtoupper(substr($customer->company_name, 0, 2)) }}
                </div>
            @endif
            <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                    <h1 class="text-xl sm:text-2xl font-black text-neutral-900 font-display tracking-tight truncate">
                        {{ $customer->company_name }} — AR Ledger
                    </h1>
                    <span class="font-mono text-xs font-bold px-2.5 py-0.5 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80">
                        {{ $customer->customer_code }}
                    </span>
                </div>
                <p class="text-xs text-neutral-500 mt-1 font-medium">
                    Reporting Period: <b class="text-neutral-900 font-mono">{{ $period_label }}</b>
                    <span class="text-neutral-300 mx-1.5">·</span>
                    GSTIN: <b class="font-mono text-neutral-700">{{ $customer->gst_number ?? 'Unregistered' }}</b>
                    <span class="text-neutral-300 mx-1.5">·</span>
                    Terms: <b class="text-neutral-700">{{ $customer->payment_terms_days }} Days Credit</b>
                </p>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap shrink-0">
            <a href="{{ route('customers.show', $customer) }}" class="px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-200/70 border border-neutral-200/80 transition-all">
                ← Back to 360 Profile
            </a>
            <a
                href="{{ route('customers.ledger.export', ['customer' => $customer, 'period' => $period, 'month' => $month, 'year' => $year, 'from' => $from, 'to' => $to]) }}"
                class="px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all flex items-center gap-1.5"
            >
                <span>📥</span>
                <span>Export CSV Ledger</span>
            </a>
        </div>
    </div>

    <!-- Period Filter Bar -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 shadow-2xs">
        <form method="GET" action="{{ route('customers.ledger', $customer) }}" class="flex flex-col md:flex-row md:items-end gap-3 text-xs">
            <div class="flex-1 grid grid-cols-1 sm:grid-cols-4 gap-3">
                <div>
                    <label class="block text-[10px] font-bold text-neutral-500 uppercase font-mono mb-1">Ledger View</label>
                    <select name="period" x-model="period" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-800 focus:ring-2 focus:ring-[#091315] focus:outline-hidden cursor-pointer">
                        <option value="monthly" {{ $period === 'monthly' ? 'selected' : '' }}>Monthly View</option>
                        <option value="yearly" {{ $period === 'yearly' ? 'selected' : '' }}>Yearly View</option>
                        <option value="custom" {{ $period === 'custom' ? 'selected' : '' }}>Custom Date Range</option>
                        <option value="all" {{ $period === 'all' ? 'selected' : '' }}>All Time</option>
                    </select>
                </div>

                <div x-show="period === 'monthly'">
                    <label class="block text-[10px] font-bold text-neutral-500 uppercase font-mono mb-1">Select Month</label>
                    <input type="month" name="month" value="{{ $month }}" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-mono font-bold text-neutral-800 focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                </div>

                <div x-show="period === 'yearly'" x-cloak>
                    <label class="block text-[10px] font-bold text-neutral-500 uppercase font-mono mb-1">Select Year</label>
                    <input type="number" min="2000" max="2100" name="year" value="{{ $year }}" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-mono font-bold text-neutral-800 focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                </div>

                <div x-show="period === 'custom'" x-cloak>
                    <label class="block text-[10px] font-bold text-neutral-500 uppercase font-mono mb-1">From Date</label>
                    <input type="date" name="from" value="{{ $from }}" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-mono font-bold text-neutral-800 focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                </div>

                <div x-show="period === 'custom'" x-cloak>
                    <label class="block text-[10px] font-bold text-neutral-500 uppercase font-mono mb-1">To Date</label>
                    <input type="date" name="to" value="{{ $to }}" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-mono font-bold text-neutral-800 focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <button type="submit" class="px-5 py-2.5 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black transition-all cursor-pointer">
                    Apply Period
                </button>
                <a href="{{ route('customers.ledger', $customer) }}" class="px-3.5 py-2.5 rounded-xl text-xs font-semibold text-neutral-600 hover:bg-neutral-100 transition-all">
                    Current Month
                </a>
            </div>
        </form>
    </div>

    <!-- Summary KPIs -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Opening Balance</span>
            <p class="text-lg font-black text-neutral-900 font-display mt-1">
                {{ formatINR(abs($opening_balance)) }}
                <span class="text-[10px] font-mono font-bold {{ $opening_balance >= 0 ? 'text-neutral-500' : 'text-emerald-600' }}">
                    {{ $opening_balance >= 0 ? 'Dr' : 'Cr (Adv)' }}
                </span>
            </p>
        </div>

        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Debits (Invoices &amp; DN)</span>
            <p class="text-lg font-black text-neutral-900 font-display mt-1">{{ formatINR($total_debits) }}</p>
        </div>

        <div class="bg-emerald-50/60 rounded-2xl border border-emerald-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-emerald-700 uppercase font-mono block">Credits (Receipts &amp; CN)</span>
            <p class="text-lg font-black text-emerald-700 font-display mt-1">{{ formatINR($total_credits) }}</p>
        </div>

        <div class="rounded-2xl border p-4 shadow-2xs {{ $closing_balance > 0 ? 'bg-rose-50/60 border-rose-200/80' : 'bg-emerald-50/60 border-emerald-200/80' }}">
            <span class="text-[10px] font-bold uppercase font-mono block {{ $closing_balance > 0 ? 'text-rose-700' : 'text-emerald-700' }}">Closing Balance</span>
            <p class="text-lg font-black font-display mt-1 {{ $closing_balance > 0 ? 'text-rose-700' : 'text-emerald-700' }}">
                {{ formatINR(abs($closing_balance)) }}
                <span class="text-[10px] font-mono font-bold">{{ $closing_balance >= 0 ? 'Dr' : 'Cr (Adv)' }}</span>
            </p>
        </div>

        <div class="bg-blue-50/60 rounded-2xl border border-blue-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-blue-700 uppercase font-mono block">Unadjusted PO Advances</span>
            <p class="text-lg font-black text-blue-700 font-display mt-1">{{ formatINR($unadjusted_advances) }}</p>
        </div>
    </div>

    <!-- Note about non-double-counted Advance Offsets -->
    <div class="bg-[#F3FED4]/60 border border-[#D7FF53] rounded-2xl px-4 py-3 text-xs text-[#091315] flex items-center justify-between gap-3 flex-wrap">
        <span class="font-bold">
            ℹ️ Cash &amp; bank advance receipts are credited once on receipt date. Internal <span class="font-mono">ADVANCE_OFFSET</span> invoice allocation entries are excluded to prevent double counting.
        </span>
        <span class="font-mono text-[11px] font-bold bg-white px-2.5 py-0.5 rounded-full border border-neutral-200">
            {{ count($entries) }} {{ Str::plural('Entry', count($entries)) }} in Window
        </span>
    </div>

    <!-- Responsive Card-Based Chronological Ledger (Zero Table) -->
    <div class="space-y-3">
        <!-- Opening Balance Card -->
        <div class="bg-[#091315] text-white rounded-2xl p-4 sm:px-6 flex flex-col sm:flex-row sm:items-center justify-between gap-2 shadow-xs">
            <div class="flex items-center gap-3">
                <span class="px-2.5 py-1 rounded-full text-[10px] font-mono font-black bg-[#D7FF53] text-[#091315]">OPENING</span>
                <div>
                    <p class="font-bold text-sm font-display">Opening Balance Brought Forward</p>
                    <p class="text-[11px] text-neutral-300 font-mono">Net balance strictly prior to {{ $from ?: 'first transaction' }}</p>
                </div>
            </div>
            <div class="text-left sm:text-right">
                <span class="text-[10px] uppercase font-mono text-neutral-400 block">Balance</span>
                <span class="font-black text-base font-display text-[#D7FF53]">
                    {{ formatINR(abs($opening_balance)) }} {{ $opening_balance >= 0 ? 'Dr' : 'Cr' }}
                </span>
            </div>
        </div>

        @if(empty($entries))
            <div class="bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 p-10 text-center space-y-2">
                <div class="text-3xl">📒</div>
                <h3 class="font-extrabold text-sm text-neutral-900 font-display">No Ledger Transactions in Selected Window</h3>
                <p class="text-xs text-neutral-500 max-w-md mx-auto">
                    There are no invoices, payment receipts, credit notes, or debit notes recorded during {{ $period_label }}. Try switching to Yearly or All Time view.
                </p>
            </div>
        @else
            @foreach($entries as $entry)
                @php
                    $isDebit = $entry['debit'] > 0;
                    $badgeStyle = match($entry['entry_type']) {
                        'INVOICE' => 'bg-neutral-900 text-[#D7FF53] border-neutral-800',
                        'DEBIT_NOTE' => 'bg-indigo-50 text-indigo-800 border-indigo-200',
                        'CREDIT_NOTE' => 'bg-amber-50 text-amber-800 border-amber-200',
                        default => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                    };
                @endphp
                <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 sm:px-6 shadow-2xs hover:border-neutral-300 transition-all flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                    <div class="flex items-start gap-3.5 min-w-0 flex-1">
                        <div class="bg-[#F5F6F8] px-3 py-2 rounded-xl border border-neutral-200/60 text-center shrink-0 min-w-[84px]">
                            <span class="text-[11px] font-mono font-black text-neutral-900 block">{{ $entry['date_display'] }}</span>
                            <span class="text-[9px] font-mono uppercase text-neutral-400 block mt-0.5">{{ $isDebit ? 'DEBIT' : 'CREDIT' }}</span>
                        </div>

                        <div class="min-w-0 space-y-1 flex-1">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold border {{ $badgeStyle }}">
                                    {{ $entry['type_label'] }}
                                </span>
                                <span class="font-mono font-black text-sm text-neutral-900">{{ $entry['reference'] }}</span>
                                @if(!empty($entry['linked_ref']))
                                    <span class="text-[10px] font-mono font-bold px-2 py-0.5 rounded-md bg-[#F5F6F8] text-neutral-600 border border-neutral-200/60">
                                        {{ $entry['linked_ref'] }}
                                    </span>
                                @endif
                                @if(!empty($entry['url']))
                                    <a href="{{ $entry['url'] }}" target="_blank" class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-[#091315] text-[#D7FF53] hover:bg-black transition-colors">
                                        {{ $entry['url_label'] ?? 'Open' }} ↗
                                    </a>
                                @endif
                            </div>
                            <p class="text-xs text-neutral-600 leading-relaxed">{{ $entry['particulars'] }}</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-3 lg:w-[340px] shrink-0 text-right border-t lg:border-t-0 pt-3 lg:pt-0 border-neutral-100">
                        <div class="bg-[#F5F6F8] p-2 rounded-xl border border-neutral-200/60">
                            <span class="text-[9px] font-bold uppercase font-mono text-neutral-400 block">Debit (+)</span>
                            <span class="font-mono font-black text-xs {{ $entry['debit'] > 0 ? 'text-neutral-900' : 'text-neutral-300' }}">
                                {{ $entry['debit'] > 0 ? formatINR($entry['debit']) : '—' }}
                            </span>
                        </div>
                        <div class="bg-emerald-50/40 p-2 rounded-xl border border-emerald-100">
                            <span class="text-[9px] font-bold uppercase font-mono text-emerald-700 block">Credit (-)</span>
                            <span class="font-mono font-black text-xs {{ $entry['credit'] > 0 ? 'text-emerald-700' : 'text-neutral-300' }}">
                                {{ $entry['credit'] > 0 ? formatINR($entry['credit']) : '—' }}
                            </span>
                        </div>
                        <div class="p-2 rounded-xl border {{ $entry['running_balance'] > 0 ? 'bg-rose-50/40 border-rose-100' : 'bg-[#F5F6F8] border-neutral-200/60' }}">
                            <span class="text-[9px] font-bold uppercase font-mono text-neutral-400 block">Running Bal</span>
                            <span class="font-mono font-black text-xs {{ $entry['running_balance'] > 0 ? 'text-rose-700' : 'text-emerald-700' }}">
                                {{ formatINR(abs($entry['running_balance'])) }} {{ $entry['running_balance'] >= 0 ? 'Dr' : 'Cr' }}
                            </span>
                        </div>
                    </div>
                </div>
            @endforeach
        @endif

        <!-- Closing Balance Card -->
        <div class="bg-[#F5F6F8] border-2 border-[#091315] rounded-2xl p-4 sm:px-6 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <span class="px-2.5 py-1 rounded-full text-[10px] font-mono font-black bg-[#091315] text-[#D7FF53]">CLOSING</span>
                <div>
                    <p class="font-extrabold text-sm text-neutral-900 font-display">Closing Balance ({{ $period_label }})</p>
                    <p class="text-[11px] text-neutral-500 font-mono">
                        Period Debits {{ formatINR($total_debits) }} · Period Credits {{ formatINR($total_credits) }}
                    </p>
                </div>
            </div>
            <div class="text-left sm:text-right">
                <span class="text-[10px] uppercase font-mono text-neutral-500 block">Net Closing Receivable</span>
                <span class="font-black text-lg font-display {{ $closing_balance > 0 ? 'text-rose-700' : 'text-emerald-700' }}">
                    {{ formatINR(abs($closing_balance)) }} {{ $closing_balance >= 0 ? 'Dr' : 'Cr (Advance)' }}
                </span>
            </div>
        </div>
    </div>
</div>
@endsection
