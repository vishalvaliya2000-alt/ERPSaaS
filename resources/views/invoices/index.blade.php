@extends('layouts.app')

@section('title', 'GST Invoices & Payment Ledger')

@section('content')
<div class="space-y-6 pb-12" x-data="invoicesPageApp()">
    <!-- 1. Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-600 border border-neutral-200/80 font-mono uppercase tracking-wider">Accounting</span>
                <span class="text-xs text-neutral-300">·</span>
                <span class="text-xs text-neutral-500 font-medium">{{ $allInvoicesCount }} Invoices Issued</span>
            </div>
            <div class="flex items-center gap-3">
                <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center font-black text-base shrink-0 shadow-xs border border-neutral-800 font-display">
                    🧾
                </div>
                <div>
                    <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Invoices & AR Ledger</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">
                        Tax invoices linked to POs and Shipment LRs, multi-PO shipment splitting, freight & other charges reconciliation.
                    </p>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            @can('create', \App\Models\Invoice::class)
                <button
                    type="button"
                    @click="openNewInvoiceModal()"
                    class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer active:scale-95"
                >
                    <span>+</span>
                    <span>Generate Invoice</span>
                </button>
            @endcan
            @can('recordReceipt', \App\Models\Invoice::class)
                <button
                    type="button"
                    @click="isNewReceiptOpen = true"
                    class="flex items-center gap-1.5 px-4 py-2.5 rounded-full text-xs font-bold text-white bg-[#091315] hover:bg-black shadow-2xs transition-all cursor-pointer active:scale-95"
                >
                    <span>💳</span>
                    <span>Payment Receipt</span>
                </button>
            @endcan
            <a href="{{ route('credit-debit-notes.index') }}" class="px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all flex items-center gap-1.5">
                <span>📑</span>
                <span>Credit & Debit Notes</span>
            </a>
            <a href="{{ route('excel.export') }}" class="px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all flex items-center gap-1.5">
                <span>📊</span>
                <span>Export Excel</span>
            </a>
        </div>
    </div>

    <!-- 2. Rule Alert Banner -->
    <div class="bg-[#F3FED4]/60 border border-[#D7FF53] rounded-2xl sm:rounded-3xl p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-neutral-900">
        <div class="flex items-center gap-3">
            <span class="text-xl">🛡️</span>
            <div>
                <span class="font-extrabold block font-display">Multi-PO Shipment Invoicing:</span>
                <span class="text-neutral-700">Split 1 Shipment LR across multiple invoices by selecting specific PO products for each invoice.</span>
            </div>
        </div>
        <span class="text-xs font-bold px-3 py-1 rounded-full bg-white text-[#091315] border border-neutral-200/80 font-mono self-start sm:self-auto shadow-2xs">
            {{ count($shipmentOptions) }} Invoicable Shipments
        </span>
    </div>

    <!-- 3. Financial KPIs -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider block font-mono">Total Invoiced</span>
            <p class="text-2xl font-black text-neutral-900 mt-1 font-display">{{ formatINR($totalBilled) }}</p>
            <p class="text-[11px] text-neutral-500 font-bold mt-1 font-mono">{{ $allInvoicesCount }} Tax Invoices</p>
        </div>

        <div class="bg-white p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider block font-mono">Total Collections</span>
            <p class="text-2xl font-black text-emerald-600 mt-1 font-display">{{ formatINR($totalReceived) }}</p>
            <p class="text-[11px] text-emerald-700 font-bold mt-1 font-mono">{{ $totalReceiptsCount }} Settlements</p>
        </div>

        <div class="bg-white p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
            <span class="text-[10px] font-bold text-neutral-400 uppercase tracking-wider block font-mono">Balance Outstanding</span>
            <p class="text-2xl font-black text-rose-600 mt-1 font-display">{{ formatINR($totalOutstanding) }}</p>
            <p class="text-[11px] text-rose-600 font-bold mt-1 font-mono">{{ $pendingCount }} Invoices Awaiting Payment</p>
        </div>
    </div>

    <!-- 4. Server-side Status Filters & Search Toolbar -->
    <div class="bg-white p-3.5 sm:p-5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="flex items-center gap-1.5 flex-wrap">
            <a
                href="{{ route('invoices.index', array_filter(['q' => $search])) }}"
                class="px-4 py-2 rounded-full text-xs font-bold transition-all flex items-center gap-1.5 font-display {{ $status === 'ALL' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'bg-[#F5F6F8] text-neutral-600 hover:text-neutral-900 border border-neutral-200/80' }}"
            >
                <span>All Invoices</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-mono {{ $status === 'ALL' ? 'bg-neutral-800 text-[#D7FF53]' : 'bg-neutral-200 text-neutral-700' }}">{{ $allInvoicesCount }}</span>
            </a>

            <a
                href="{{ route('invoices.index', array_filter(['q' => $search, 'status' => 'UNPAID'])) }}"
                class="px-4 py-2 rounded-full text-xs font-bold transition-all flex items-center gap-1.5 font-display {{ $status === 'UNPAID' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'bg-[#F5F6F8] text-neutral-600 hover:text-neutral-900 border border-neutral-200/80' }}"
            >
                <span>⏳ Awaiting Payment</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-mono {{ $status === 'UNPAID' ? 'bg-neutral-800 text-[#D7FF53]' : 'bg-amber-100 text-amber-800' }}">{{ $pendingCount }}</span>
            </a>

            <a
                href="{{ route('invoices.index', array_filter(['q' => $search, 'status' => 'OVERDUE'])) }}"
                class="px-4 py-2 rounded-full text-xs font-bold transition-all flex items-center gap-1.5 font-display {{ $status === 'OVERDUE' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'bg-[#F5F6F8] text-neutral-600 hover:text-neutral-900 border border-neutral-200/80' }}"
            >
                <span>🚨 Overdue</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-mono {{ $status === 'OVERDUE' ? 'bg-neutral-800 text-[#D7FF53]' : 'bg-rose-100 text-rose-800' }}">{{ $overdueCount }}</span>
            </a>

            <a
                href="{{ route('invoices.index', array_filter(['q' => $search, 'status' => 'PAID'])) }}"
                class="px-4 py-2 rounded-full text-xs font-bold transition-all flex items-center gap-1.5 font-display {{ $status === 'PAID' ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'bg-[#F5F6F8] text-neutral-600 hover:text-neutral-900 border border-neutral-200/80' }}"
            >
                <span>✓ Fully Settled</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-mono {{ $status === 'PAID' ? 'bg-neutral-800 text-[#D7FF53]' : 'bg-emerald-100 text-emerald-800' }}">{{ $paidCount }}</span>
            </a>
        </div>

        <form method="GET" action="{{ route('invoices.index') }}" class="flex items-center gap-2 w-full lg:w-80">
            @if($status !== 'ALL')
                <input type="hidden" name="status" value="{{ $status }}">
            @endif
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-neutral-400 text-xs">🔍</span>
                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search Invoice #, customer, PO, LR..."
                    class="w-full pl-9 pr-7 py-2 rounded-full text-xs bg-[#F5F6F8] border border-neutral-200/80 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-[#091315] transition-all placeholder:text-neutral-400"
                >
                @if($search !== '')
                    <a href="{{ route('invoices.index', array_filter(['status' => $status !== 'ALL' ? $status : null])) }}"
                       class="absolute inset-y-0 right-0 pr-2.5 flex items-center text-neutral-400 hover:text-neutral-600 text-xs">✕</a>
                @endif
            </div>
            <button type="submit" class="px-4 py-2 rounded-full text-xs font-bold text-white bg-[#091315] hover:bg-black cursor-pointer shrink-0">
                Search
            </button>
        </form>
    </div>

    <!-- 5. INVOICE & AR LEDGER CARDS GRID (Zero Tables) -->
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
        @forelse($invoices as $inv)
            @php
                $rel = formatRelativeDate($inv->due_date);
                $hasPayments = $inv->amount_received > 0 || $inv->receipts->count() > 0 || in_array($inv->status, ['PAID', 'PART_PAID'], true);
                $currentGstRate = (float) $inv->subtotal > 0 ? round(((float) $inv->gst_amount / (float) $inv->subtotal) * 100, 2) : 0.0;
                $effectiveShipment = $resolvedShipments[$inv->public_id] ?? null;
                $poList = array_filter(array_map('trim', explode(',', $inv->display_po_numbers)));
                $matSub = (float) $inv->material_subtotal > 0 ? (float) $inv->material_subtotal : (float) $inv->subtotal;
                $otherCharges = (float) $inv->material_subtotal > 0
                    ? max(0.0, round((float) $inv->subtotal - (float) $inv->material_subtotal - (float) $inv->freight_amount, 2))
                    : 0.0;

                $effectiveTotal = $inv->adjusted_total_amount;
                $effectiveCollected = $effectiveTotal > 0 ? min(100, round(($inv->amount_received / $effectiveTotal) * 100)) : 100;

                $invoicePayload = [
                    'public_id' => $inv->public_id,
                    'invoice_number' => $inv->invoice_number,
                    'invoice_date_formatted' => $inv->invoice_date_formatted,
                    'due_date_formatted' => $inv->due_date_formatted,
                    'material_subtotal' => $matSub,
                    'freight_amount' => (float) $inv->freight_amount,
                    'other_charges' => $otherCharges,
                    'subtotal' => (float) $inv->subtotal,
                    'notes' => $inv->notes,
                    'customer' => $inv->customer ? [
                        'public_id' => $inv->customer->public_id,
                        'company_name' => $inv->customer->company_name,
                        'payment_terms_days' => (int) ($inv->customer->payment_terms_days ?? 30),
                    ] : null,
                ];
            @endphp

            <div class="bg-white rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:shadow-md transition-all duration-200 flex flex-col justify-between overflow-hidden group">
                <!-- Card Header: Invoice No + Status Pill -->
                <div class="p-4 pb-3 border-b border-neutral-100 bg-[#F5F6F8]/60 flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <div class="w-8 h-8 rounded-xl bg-[#091315] text-[#D7FF53] flex items-center justify-center text-xs shrink-0 border border-neutral-800 shadow-xs">
                            🧾
                        </div>
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="font-mono font-black text-sm text-neutral-900 block truncate">{{ $inv->invoice_number }}</span>
                                <a href="{{ route('invoices.pdf', $inv) }}" target="_blank" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9px] font-bold bg-[#091315] text-[#D7FF53] hover:bg-black transition-colors" title="Download Official Tax Invoice PDF">
                                    📄 PDF
                                </a>
                                @if($inv->documents->isNotEmpty() && $inv->documents->first())
                                    <a href="{{ route('documents.preview', $inv->documents->first()) }}" target="_blank" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9px] font-bold bg-amber-50 text-amber-800 border border-amber-200 hover:bg-amber-100 transition-colors" title="View Supporting Document">
                                        📎 Doc
                                    </a>
                                @endif
                            </div>
                            <span class="text-[10px] text-neutral-400 block font-mono">{{ $inv->invoice_date?->format('d M Y') ?? '—' }}</span>
                        </div>
                    </div>

                    <span
                        class="px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider shrink-0 border font-mono {{ $inv->status === 'PAID' || $inv->is_settled ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : ($rel['isOverdue'] && $inv->adjusted_balance_due > 0 ? 'bg-rose-50 text-rose-700 border-rose-200 animate-pulse' : ($inv->status === 'PART_PAID' || $inv->amount_received > 0 ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-[#F5F6F8] text-neutral-700 border-neutral-200/80')) }}"
                    >
                        @if($inv->status === 'PAID' || $inv->is_settled) ✓ Settled
                        @elseif($rel['isOverdue'] && $inv->adjusted_balance_due > 0) 🚨 Overdue
                        @elseif($inv->status === 'PART_PAID' || $inv->amount_received > 0) ⚡ Part Paid
                        @else ⏳ Issued
                        @endif
                    </span>
                </div>

                <!-- Card Body -->
                <div class="p-4 space-y-3.5 flex-1">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            @if($inv->customer)
                                <a href="{{ route('customers.show', $inv->customer) }}" class="font-black text-sm text-neutral-900 hover:text-neutral-600 truncate font-display" title="{{ $inv->customer->company_name }}">
                                    {{ $inv->customer->company_name }}
                                </a>
                            @else
                                <span class="font-black text-sm text-neutral-900 truncate font-display">Client</span>
                            @endif
                            <span class="text-[10px] font-bold shrink-0 px-2 py-0.5 rounded-full font-mono {{ $rel['isOverdue'] && $inv->adjusted_balance_due > 0 ? 'bg-rose-50 text-rose-700 border border-rose-200 font-extrabold' : 'bg-[#F5F6F8] text-neutral-600 border border-neutral-200/60' }}">
                                {{ $rel['text'] }}
                            </span>
                        </div>
                        <div class="text-[11px] text-neutral-500 mt-0.5 font-mono flex items-center justify-between gap-2">
                            <span>Due: <b class="text-neutral-700">{{ $inv->due_date?->format('d M Y') ?? '—' }}</b></span>
                            <span>GST: <b class="text-neutral-700">{{ rtrim(rtrim(number_format($currentGstRate, 2), '0'), '.') }}%</b></span>
                        </div>
                    </div>

                    <!-- Linked POs & Shipment LR Strip (with Authenticated LR Link, Zero Tracking) -->
                    <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-2">
                        <div class="flex items-center justify-between text-xs">
                            <span class="text-[10px] uppercase tracking-wider font-bold text-neutral-400 font-mono">Linked Order(s)</span>
                            <div class="flex items-center gap-1 flex-wrap justify-end">
                                @forelse($poList as $p)
                                    <span class="px-2 py-0.5 rounded-full bg-white text-neutral-800 font-mono font-bold text-[10px] border border-neutral-200/80 shadow-2xs">
                                        {{ trim($p) }}
                                    </span>
                                @empty
                                    <span class="text-neutral-400 font-mono text-[10px]">Direct PO</span>
                                @endforelse
                            </div>
                        </div>

                        <div class="flex items-center justify-between pt-1 border-t border-neutral-200/60">
                            <span class="text-[10px] uppercase tracking-wider font-bold text-neutral-400 font-mono">Transport Bilty</span>
                            @if($effectiveShipment)
                                <div class="flex items-center gap-1.5">
                                    <span class="font-mono font-bold text-[10px] text-neutral-900 bg-amber-50 px-2 py-0.5 rounded-full border border-amber-200">
                                        LR-{{ $effectiveShipment->lr_number ?: $effectiveShipment->shipment_number }}
                                    </span>
                                    @if($effectiveShipment->lr_url)
                                        <a
                                            href="{{ route('shipments.lr', $effectiveShipment) }}"
                                            target="_blank"
                                            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9px] font-extrabold bg-[#091315] text-[#D7FF53] hover:bg-neutral-800 shadow-2xs transition-colors"
                                            title="View Authenticated LR Document"
                                        >
                                            <span>📄 View LR</span>
                                        </a>
                                    @endif
                                </div>
                            @else
                                <span class="text-xs text-neutral-400 italic">No LR linked</span>
                            @endif
                        </div>
                    </div>

                    <!-- Payment Progress Bar -->
                    <div class="space-y-1">
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="font-bold text-neutral-600">Settlement Progress</span>
                            <span class="font-mono font-bold {{ $inv->adjusted_balance_due > 0 ? 'text-amber-700' : 'text-emerald-700' }}">
                                {{ $effectiveCollected }}% Collected
                            </span>
                        </div>
                        <div class="w-full h-2 rounded-full bg-neutral-100 overflow-hidden flex">
                            <div class="h-full bg-[#091315] rounded-full transition-all duration-500" style="width: {{ $effectiveCollected }}%"></div>
                        </div>
                    </div>

                    @if($inv->total_debited_amount > 0 || $inv->total_credited_amount > 0)
                        <div class="flex items-center justify-between text-[10px] font-mono font-bold px-2.5 py-1.5 bg-amber-50/80 border border-amber-200/80 rounded-xl text-amber-900">
                            <span>📑 Linked Notes:</span>
                            <span class="space-x-1.5">
                                @if($inv->total_debited_amount > 0)
                                    <span class="text-amber-800 font-extrabold">+{{ formatINR($inv->total_debited_amount) }} DN</span>
                                @endif
                                @if($inv->total_credited_amount > 0)
                                    <span class="text-rose-700 font-extrabold">-{{ formatINR($inv->total_credited_amount) }} CN</span>
                                @endif
                            </span>
                        </div>
                    @endif

                    <!-- 3-Tile Financial Breakdown -->
                    <div class="grid grid-cols-3 gap-2 pt-2 border-t border-neutral-100 text-center">
                        <div class="p-2 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60">
                            <span class="text-[9px] uppercase tracking-wider text-neutral-400 font-bold block font-mono">Billed</span>
                            <span class="font-black text-neutral-900 text-xs mt-0.5 block truncate font-mono">
                                {{ formatINR($inv->total_amount) }}
                            </span>
                            @if($inv->total_debited_amount > 0 || $inv->total_credited_amount > 0)
                                <span class="text-[8px] text-amber-800 font-extrabold block truncate font-mono">Adj: {{ formatINR($inv->adjusted_total_amount) }}</span>
                            @elseif($inv->freight_amount > 0 || $otherCharges > 0)
                                <span class="text-[8px] text-emerald-700 font-bold block truncate font-mono">
                                    (+{{ formatINR((float) $inv->freight_amount + $otherCharges) }} chg)
                                </span>
                            @endif
                        </div>

                        <div class="p-2 bg-emerald-50/50 rounded-2xl border border-emerald-100">
                            <span class="text-[9px] uppercase tracking-wider text-emerald-700 font-bold block font-mono">Received</span>
                            <span class="font-black text-emerald-700 text-xs mt-0.5 block truncate font-mono">
                                {{ formatINR($inv->amount_received) }}
                            </span>
                        </div>

                        <div class="p-2 rounded-2xl border {{ $inv->adjusted_balance_due > 0 ? 'bg-rose-50/50 border-rose-100' : 'bg-[#F5F6F8] border-neutral-200/60' }}">
                            <span class="text-[9px] uppercase tracking-wider font-bold block font-mono {{ $inv->adjusted_balance_due > 0 ? 'text-rose-700' : 'text-neutral-400' }}">
                                Due
                            </span>
                            <span class="font-black text-xs mt-0.5 block truncate font-mono {{ $inv->adjusted_balance_due > 0 ? 'text-rose-700' : 'text-neutral-400' }}">
                                {{ formatINR($inv->adjusted_balance_due) }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Card Footer Actions -->
                <div class="p-3 bg-[#F5F6F8]/80 border-t border-neutral-100 flex items-center justify-between gap-2 flex-wrap">
                    <div>
                        @if($inv->adjusted_balance_due > 0)
                            @can('recordReceipt', [\App\Models\Invoice::class, $inv])
                                <button
                                    type="button"
                                    @click="openReceiptModal(@js($inv->public_id), {{ $inv->adjusted_balance_due }})"
                                    class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-transform active:scale-95 cursor-pointer"
                                >
                                    <span>💳</span>
                                    <span>Record Payment</span>
                                </button>
                            @endcan
                        @else
                            <span class="text-xs font-bold text-emerald-700 flex items-center gap-1 pl-1 font-mono">
                                <span>✓</span>
                                <span>100% Settled</span>
                            </span>
                        @endif
                    </div>

                    <div class="flex items-center gap-1.5">
                        <a
                            href="{{ route('invoices.pdf', $inv) }}"
                            target="_blank"
                            class="px-2.5 py-1.5 rounded-full text-xs font-bold text-neutral-800 bg-white hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-colors flex items-center gap-1"
                            title="Download Tax Invoice PDF"
                        >
                            <span>📄</span>
                            <span>PDF</span>
                        </a>
                        <a
                            href="{{ route('credit-debit-notes.index', ['q' => $inv->invoice_number]) }}"
                            class="px-2.5 py-1.5 rounded-full text-xs font-bold text-neutral-800 bg-white hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-colors flex items-center gap-1"
                            title="Credit / Debit Notes linked to this Invoice"
                        >
                            <span>📑</span>
                            <span>Note</span>
                        </a>
                        @if(!$hasPayments)
                            @can('update', $inv)
                                <button
                                    type="button"
                                    @click="openEditModal(@js($invoicePayload), {{ $currentGstRate }})"
                                    class="px-3 py-1.5 rounded-full text-xs font-bold text-neutral-700 bg-white hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-colors cursor-pointer"
                                    title="Edit Invoice Details"
                                >
                                    ✏️ Edit
                                </button>
                            @endcan

                            @can('delete', $inv)
                                <form action="{{ route('invoices.destroy', $inv) }}" method="POST" x-data="vertixFormSubmit()" @submit="if (!confirm('Are you sure you want to delete Invoice {{ $inv->invoice_number }}? This will deduct {{ formatINR($inv->total_amount) }} from customer ledger.')) { $event.preventDefault(); return false; } return onSubmit($event);">
                                    @csrf
                                    <button
                                        type="submit"
                                        :disabled="isSubmitting"
                                        class="p-1.5 rounded-full text-rose-600 bg-white hover:bg-rose-50 border border-rose-200 shadow-2xs transition-colors cursor-pointer text-xs font-bold disabled:opacity-50"
                                        title="Delete Invoice"
                                    >
                                        🗑️
                                    </button>
                                </form>
                            @endcan
                        @else
                            <span class="px-2.5 py-1 rounded-full text-[10px] font-bold text-neutral-400 bg-neutral-100 border border-neutral-200/60 font-mono" title="Settled against receipts">
                                🔒 Locked
                            </span>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="col-span-full bg-white rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
                <x-empty-state
                    icon="🧾"
                    title="No Invoices Issued"
                    description="No tax invoices match your current filter. Generate an invoice linked to a PO or Shipment LR."
                    actionText="Generate Invoice"
                    actionClick="openNewInvoiceModal()"
                />
            </div>
        @endforelse
    </div>

    <x-pagination :paginator="$invoices" label="tax invoices" />

    <!-- 6. PAYMENT RECEIPTS AUDIT CARDS (Zero Tables) -->
    <div class="bg-white rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] overflow-hidden w-full p-4 sm:p-6 space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-neutral-100">
            <div class="flex items-center gap-2.5">
                <span class="text-base">💳</span>
                <h3 class="font-black text-sm text-neutral-900 font-display tracking-tight">Payment Receipts & Bank Settlements</h3>
            </div>
            <div class="flex items-center gap-2">
                <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200/60 font-mono">
                    {{ $bankCreditsCount }} Bank Credits
                </span>
                @if($advanceOffsetsCount > 0)
                    <span class="text-[11px] font-bold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200/60 font-mono">
                        {{ $advanceOffsetsCount }} Offsets
                    </span>
                @endif
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            @forelse($receipts as $r)
                <div class="p-3.5 rounded-2xl border border-neutral-200/80 {{ $r->payment_mode === 'ADVANCE_OFFSET' ? 'bg-amber-50/30' : 'bg-[#F5F6F8]/60' }} flex flex-col justify-between gap-2.5 text-xs">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="font-mono font-black text-neutral-900">{{ $r->invoice->invoice_number ?? '—' }}</span>
                                @if($r->payment_mode === 'ADVANCE_OFFSET')
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-mono font-bold">⚡ ADVANCE_OFFSET</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full bg-white text-neutral-800 border border-neutral-200 text-[10px] font-mono font-bold">{{ $r->payment_mode }}</span>
                                @endif
                            </div>
                            @if($r->customer)
                                <a href="{{ route('customers.show', $r->customer) }}" class="font-bold text-neutral-800 hover:underline font-display block truncate mt-0.5">
                                    {{ $r->customer->company_name }}
                                </a>
                            @else
                                <span class="font-bold text-neutral-500 block mt-0.5">—</span>
                            @endif
                        </div>

                        <div class="text-right shrink-0">
                            <span class="font-black font-mono text-sm {{ $r->payment_mode === 'ADVANCE_OFFSET' ? 'text-amber-800' : 'text-emerald-700' }} block">
                                {{ formatINR($r->amount_received) }}
                            </span>
                            <span class="text-[10px] text-neutral-500 font-mono">{{ $r->receipt_date?->format('d M Y') ?? '—' }}</span>
                        </div>
                    </div>

                    <div class="pt-2 border-t border-neutral-200/60 flex items-center justify-between gap-2 text-[11px] text-neutral-500">
                        <span class="font-mono truncate">Ref: <b class="text-neutral-700">{{ $r->reference_number ?: '—' }}</b></span>
                        <span class="truncate max-w-[60%]" title="{{ $r->remarks }}">{{ $r->remarks ?: 'Payment settled' }}</span>
                    </div>
                </div>
            @empty
                <div class="col-span-full py-8 text-center text-xs text-neutral-400 italic">
                    No payment receipts logged yet.
                </div>
            @endforelse
        </div>

        <x-pagination :paginator="$receipts" label="payment receipts" />
    </div>

    <!-- 7. Generate Invoice Modal (With Multi-PO Shipment Item Allocation) -->
    <template x-teleport="body">
        <div x-show="isNewInvoiceOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewInvoiceOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-3xl overflow-hidden max-h-[92vh] flex flex-col" x-data="invoiceModalForm()">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            🧾
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Generate New Tax Invoice</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Match against Shipment LR • Multi-PO Product Allocation</p>
                        </div>
                    </div>
                    <button type="button" @click="isNewInvoiceOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors">✕</button>
                </div>

                <form action="{{ route('invoices.store') }}" method="POST" enctype="multipart/form-data" class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf

                    <!-- Customer Account -->
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Customer Account *</label>
                        <select name="customer_id" x-model="selectedCustomerPublicId" @change="onCustomerChange()" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold bg-white" required>
                            <option value="">-- Choose Customer --</option>
                            @foreach($customers as $c)
                                <option value="{{ $c->public_id }}" data-credit-days="{{ $c->payment_terms_days ?? 30 }}">{{ $c->company_name }} ({{ $c->customer_code }}) · {{ $c->payment_terms_days ?? 30 }}D Credit · {{ $c->city }}</option>
                            @endforeach
                        </select>
                    </div>

                    @if($salespeople->isNotEmpty())
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Assigned Sales Representative</label>
                            <select name="salesperson_id" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-medium bg-white">
                                <option value="">Default (Logged-in User)</option>
                                @foreach($salespeople as $sp)
                                    <option value="{{ $sp->public_id }}">{{ $sp->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    <!-- Shipment LR Link (Optional) -->
                    <div x-show="selectedCustomerPublicId">
                        <div class="flex items-center justify-between mb-1">
                            <label class="block font-bold text-slate-700">Linked Commercial Shipment / LR (Auto-fills Dispatched Items)</label>
                            <span class="text-[10px] text-brand-700 font-bold" x-text="getAvailableShipments().length + ' Un-invoiced LR(s) Available'"></span>
                        </div>
                        <select name="commercial_shipment_id" x-model="selectedShipmentPublicId" @change="onShipmentChange()" class="w-full px-3 py-2 border border-slate-300 rounded-xl bg-amber-50/70 font-medium text-xs">
                            <option value="">-- Direct Invoice (No LR Link) --</option>
                            <template x-for="ship in getAvailableShipments()" :key="ship.public_id">
                                <option :value="ship.public_id" x-text="'LR-' + ship.lr_number + ' · ' + ship.transporter + ' (' + ship.shipment_date + ') — Un-invoiced: ₹' + Number(ship.remaining_material_amount).toLocaleString('en-IN') + (ship.unadjusted_advance > 0 ? ' [⚡ Advance: ₹' + Number(ship.unadjusted_advance).toLocaleString('en-IN') + ']' : '')"></option>
                            </template>
                        </select>
                    </div>

                    <!-- DISPATCHED ITEMS ALLOCATION -->
                    <div x-show="selectedShipment && shipmentItems.length > 0" class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-3">
                        <div class="flex items-center justify-between">
                            <div>
                                <span class="font-black text-slate-900 block">Select Dispatched Products to Include in THIS Invoice:</span>
                                <span class="text-[11px] text-slate-500">Check items from this LR to bill on this Tax Invoice</span>
                            </div>
                            <span class="text-[10px] font-bold px-2 py-0.5 rounded bg-brand-100 text-brand-800" x-text="getSelectedCount() + ' Selected'"></span>
                        </div>

                        <div class="space-y-2">
                            <template x-for="(item, idx) in shipmentItems" :key="item.id">
                                <div class="p-3 rounded-xl border transition-all" :class="item.selected ? 'bg-white border-brand-400 ring-2 ring-brand-400/20 shadow-xs' : (item.remaining_amount <= 0 ? 'bg-slate-100/80 border-slate-200 opacity-60' : 'bg-slate-100/40 border-slate-200')">
                                    <div class="flex items-start justify-between gap-3">
                                        <label class="flex items-start gap-2.5 cursor-pointer flex-1">
                                            <input
                                                type="checkbox"
                                                x-model="item.selected"
                                                @change="recalculateFromShipmentItems()"
                                                :disabled="item.remaining_amount <= 0"
                                                class="mt-0.5 rounded text-brand-600 cursor-pointer"
                                            >
                                            <div>
                                                <div class="flex items-center gap-2">
                                                    <span class="px-1.5 py-0.5 rounded bg-slate-900 text-white font-mono font-bold text-[10px]" x-text="item.sales_order_number"></span>
                                                    <span class="font-bold text-slate-900" x-text="item.product_name"></span>
                                                </div>
                                                <div class="text-[11px] text-slate-500 mt-0.5">
                                                    Shipped: <b x-text="item.quantity + ' KG'"></b> @ ₹<span x-text="item.rate"></span>/KG = ₹<span x-text="Number(item.total_value).toLocaleString('en-IN')"></span>
                                                    <span x-show="item.invoiced_amount > 0" class="text-amber-700 ml-1 font-semibold">(Already Invoiced: ₹<span x-text="Number(item.invoiced_amount).toLocaleString('en-IN')"></span>)</span>
                                                </div>
                                            </div>
                                        </label>

                                        <div class="text-right">
                                            <template x-if="item.remaining_amount > 0">
                                                <div>
                                                    <span class="text-[10px] text-slate-400 uppercase font-bold block">Invoicing Amount</span>
                                                    <span class="font-black text-slate-900" x-text="'₹' + Number(item.remaining_amount).toLocaleString('en-IN')"></span>
                                                </div>
                                            </template>
                                            <template x-if="item.remaining_amount <= 0">
                                                <span class="text-[10px] font-bold px-2 py-0.5 rounded bg-emerald-100 text-emerald-800">100% Invoiced ✓</span>
                                            </template>
                                        </div>
                                    </div>

                                    <template x-if="item.selected && item.remaining_amount > 0">
                                        <div>
                                            <input type="hidden" :name="'selected_items[' + idx + '][commercial_shipment_item_id]'" :value="item.id">
                                            <input type="hidden" :name="'selected_items[' + idx + '][quantity]'" :value="item.remaining_quantity">
                                            <input type="hidden" :name="'selected_items[' + idx + '][rate]'" :value="item.rate">
                                            <input type="hidden" :name="'selected_items[' + idx + '][amount]'" :value="item.remaining_amount">
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>

                        <div class="pt-2 flex items-center justify-between text-xs border-t border-slate-200">
                            <span class="text-slate-600 font-medium">Auto-Linked Purchase Orders:</span>
                            <div class="flex items-center gap-1">
                                <template x-for="po in detectedPoNumbers" :key="po">
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-900 font-mono font-bold text-[11px]" x-text="po"></span>
                                </template>
                                <span x-show="detectedPoNumbers.length === 0" class="text-slate-400 italic">None selected</span>
                            </div>
                        </div>
                    </div>

                    <!-- DIRECT LINE ITEMS -->
                    <div class="space-y-3 pt-2" x-show="!selectedShipment && selectedCustomerPublicId">
                        <div class="flex items-center justify-between">
                            <div>
                                <span class="font-black text-sm text-slate-900">Direct Product Line Items</span>
                                <p class="text-[11px] text-slate-500">Add products and link to buyer PO</p>
                            </div>
                            <button
                                type="button"
                                @click="addDirectItemRow()"
                                class="px-3 py-1.5 rounded-xl text-xs font-bold text-brand-700 bg-brand-50 hover:bg-brand-100 border border-brand-200 flex items-center gap-1 cursor-pointer transition-all shadow-2xs"
                            >
                                + Add Line Item
                            </button>
                        </div>

                        <div class="space-y-2.5">
                            <template x-for="(item, idx) in directItems" :key="idx">
                                <div class="p-3 bg-slate-50 rounded-2xl border border-slate-200 space-y-2 relative">
                                    <button
                                        type="button"
                                        x-show="directItems.length > 1"
                                        @click="removeDirectItemRow(idx)"
                                        class="absolute top-2 right-2 text-slate-400 hover:text-rose-600 font-black cursor-pointer text-sm"
                                        title="Remove Line"
                                    >
                                        ✕
                                    </button>

                                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 items-end pr-0 sm:pr-5">
                                        <div class="sm:col-span-5">
                                            <label class="block font-bold text-slate-700 mb-1 text-[11px]" x-text="'Item #' + (idx + 1) + ' Product *'"></label>
                                            <select :name="'items[' + idx + '][product_id]'" x-model="item.product_public_id" @change="onProductSelect(item, $event)" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg font-medium text-xs bg-white" required>
                                                @foreach($products as $p)
                                                    <option value="{{ $p->public_id }}" data-rate="{{ $p->standard_rate }}">{{ $p->product_name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="sm:col-span-3">
                                            <label class="block font-bold text-slate-700 mb-1 text-[11px]">Sales Order (PO)</label>
                                            <select :name="'items[' + idx + '][order_id]'" x-model="item.order_public_id" @change="recalculateDirectTotals(); calculateDueDate();" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg font-medium text-xs bg-white">
                                                <option value="">-- Direct Sale --</option>
                                                <template x-for="ord in getCustomerOrders()" :key="ord.public_id">
                                                    <option :value="ord.public_id" x-text="ord.order_number + (ord.po_number ? ' (' + ord.po_number + ')' : '')"></option>
                                                </template>
                                            </select>
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="block font-bold text-slate-700 mb-1 text-[11px]">Qty (KG) *</label>
                                            <input type="number" step="0.5" :name="'items[' + idx + '][quantity]'" x-model="item.quantity" @input="recalculateDirectTotals()" placeholder="5000" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg font-bold text-xs bg-white text-right" required>
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="block font-bold text-slate-700 mb-1 text-[11px]">Rate/KG (₹) *</label>
                                            <input type="number" step="0.5" :name="'items[' + idx + '][rate]'" x-model="item.rate" @input="recalculateDirectTotals()" placeholder="120" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg font-bold text-xs bg-white text-right" required>
                                        </div>
                                    </div>

                                    <div class="flex justify-between items-center pt-1 text-[11px] text-slate-500 font-medium px-1">
                                        <span x-text="'Weight: ' + ((parseFloat(item.quantity) || 0) / 1000).toFixed(2) + ' MT (' + (parseFloat(item.quantity) || 0).toLocaleString('en-IN') + ' KG)'"></span>
                                        <span>
                                            Line Value: <b class="text-slate-900 font-black ml-1" x-text="'₹' + ((parseFloat(item.quantity) || 0) * (parseFloat(item.rate) || 0)).toLocaleString('en-IN')"></b>
                                        </span>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>

                    <!-- Invoice No, Date & Payment Terms -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Invoice Number *</label>
                            <input type="text" name="invoice_number" value="{{ old('invoice_number') }}" placeholder="e.g. INV-158" class="w-full px-3 py-2 border border-slate-300 rounded-xl font-mono font-bold text-xs" required>
                        </div>
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Invoice Date *</label>
                            <input type="date" name="invoice_date" x-model="invoiceDate" @change="onInvoiceDateChange()" @input="onInvoiceDateChange()" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-semibold text-slate-800" required>
                        </div>
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-bold text-slate-700">Payment Due Date *</label>
                                <span class="text-[10px] font-bold px-1.5 py-0.5 rounded text-brand-800 bg-brand-50 border border-brand-200" x-show="creditTermsReason" x-text="creditTermsReason"></span>
                            </div>
                            <input type="date" name="due_date" x-model="dueDate" class="w-full px-3 py-2 border border-slate-300 rounded-xl text-xs font-bold text-slate-900" required>

                            <div class="flex items-center gap-1 mt-1.5 overflow-x-auto py-0.5">
                                <button type="button" @click="applyPresetDays(0, '⚡ Immediate / Advance')" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border transition-colors cursor-pointer" :class="activeCreditDays === 0 ? 'bg-slate-900 text-[#D7FF53] border-slate-900 font-bold' : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border-slate-200'">0D Adv</button>
                                <button type="button" @click="applyPresetDays(15, '15 Days Credit')" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border transition-colors cursor-pointer" :class="activeCreditDays === 15 ? 'bg-slate-900 text-[#D7FF53] border-slate-900 font-bold' : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border-slate-200'">15D</button>
                                <button type="button" @click="applyPresetDays(30, '30 Days Credit')" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border transition-colors cursor-pointer" :class="activeCreditDays === 30 ? 'bg-slate-900 text-[#D7FF53] border-slate-900 font-bold' : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border-slate-200'">30D</button>
                                <button type="button" @click="applyPresetDays(45, '45 Days Credit')" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border transition-colors cursor-pointer" :class="activeCreditDays === 45 ? 'bg-slate-900 text-[#D7FF53] border-slate-900 font-bold' : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border-slate-200'">45D</button>
                                <button type="button" @click="applyPresetDays(60, '60 Days Credit')" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border transition-colors cursor-pointer" :class="activeCreditDays === 60 ? 'bg-slate-900 text-[#D7FF53] border-slate-900 font-bold' : 'bg-slate-100 hover:bg-slate-200 text-slate-700 border-slate-200'">60D</button>
                                <button type="button" @click="applyCustomerDefaultDays()" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border transition-colors cursor-pointer bg-amber-50 hover:bg-amber-100 text-amber-800 border-amber-200">Client Terms</button>
                            </div>
                        </div>
                    </div>

                    <input type="hidden" name="material_subtotal" :value="materialSubtotal">

                    <!-- Tax & Additional Charges -->
                    <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-3">
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">GST Tax Rate</label>
                                <select name="gst_rate" x-model="gstRate" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-xl bg-white font-bold text-xs">
                                    <option value="0">0% (Exempt/Export)</option>
                                    <option value="5">5% (Standard)</option>
                                    <option value="12">12%</option>
                                    <option value="18">18%</option>
                                </select>
                            </div>
                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label class="block font-bold text-slate-700 text-xs">Freight (₹)</label>
                                    <span class="text-[10px] font-bold px-1.5 py-0.2 rounded" :class="freightMode === 'PAID' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'" x-text="'LR: ' + freightMode"></span>
                                </div>
                                <input type="number" step="0.01" min="0" name="freight_amount" x-model="freightAmount" placeholder="0" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-xl bg-white font-bold text-xs">
                            </div>
                            <div>
                                <label class="block font-bold text-slate-700 mb-1">Other / Insurance (₹)</label>
                                <input type="number" step="0.01" min="0" name="other_charges" x-model="otherCharges" placeholder="0" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-xl bg-white font-bold text-xs">
                            </div>
                        </div>
                    </div>

                    <!-- Live Breakdown Summary -->
                    <div class="p-4 bg-slate-900 text-white rounded-2xl space-y-1.5 text-xs shadow-inner">
                        <div class="flex items-center justify-between text-slate-400">
                            <span>Material Subtotal:</span>
                            <span class="font-bold text-white font-mono" x-text="'₹' + (materialSubtotal ? Number(materialSubtotal).toLocaleString('en-IN') : '0')"></span>
                        </div>
                        <div x-show="parseFloat(freightAmount) > 0" class="flex items-center justify-between text-emerald-400">
                            <span>Freight / Transport Charges:</span>
                            <span class="font-bold text-emerald-400 font-mono" x-text="'+ ₹' + Number(freightAmount || 0).toLocaleString('en-IN')"></span>
                        </div>
                        <div x-show="parseFloat(otherCharges) > 0" class="flex items-center justify-between text-slate-300">
                            <span>Other Charges / Insurance:</span>
                            <span class="font-mono text-slate-200" x-text="'+ ₹' + Number(otherCharges || 0).toLocaleString('en-IN')"></span>
                        </div>
                        <div class="flex items-center justify-between text-slate-400">
                            <span>GST Amount (<span x-text="gstRate"></span>%):</span>
                            <span class="font-mono text-slate-200" x-text="'₹' + getGstAmount().toLocaleString('en-IN', {maximumFractionDigits: 2})"></span>
                        </div>
                        <div class="flex items-center justify-between pt-2 border-t border-slate-800 text-white font-black">
                            <span class="text-xs uppercase tracking-wider text-amber-300">Total Invoice Amount:</span>
                            <span class="text-base text-amber-400 font-mono" x-text="'₹' + getTotalAmount().toLocaleString('en-IN', {maximumFractionDigits: 2})"></span>
                        </div>

                        <div x-show="getAvailableAdvance() > 0" class="pt-3 border-t border-slate-800/80 space-y-2.5">
                            <div class="flex items-center justify-between">
                                <span class="flex items-center gap-1.5 font-bold text-[#D7FF53]">
                                    <span>⚡ PO Advance Adjustment:</span>
                                    <span class="text-[9px] px-1.5 py-0.5 rounded bg-[#D7FF53]/20 text-[#D7FF53] font-mono font-extrabold uppercase" x-text="advanceMode"></span>
                                </span>
                                <span class="text-[11px] font-mono text-slate-300">
                                    Available on PO: <b class="text-[#D7FF53]" x-text="'₹' + Number(getAvailableAdvance()).toLocaleString('en-IN')"></b>
                                </span>
                            </div>

                            <div class="grid grid-cols-3 gap-1.5 bg-slate-950/70 p-1 rounded-xl border border-slate-800">
                                <button type="button" @click="setAdvanceMode('FULL')" class="py-1 px-2 rounded-lg font-bold text-[11px] transition-all cursor-pointer flex items-center justify-center gap-1" :class="advanceMode === 'FULL' ? 'bg-[#D7FF53] text-[#091315] shadow-xs' : 'text-slate-400 hover:text-white hover:bg-slate-800/60'">
                                    <span>Full (100%)</span>
                                </button>
                                <button type="button" @click="setAdvanceMode('PROPORTIONAL')" class="py-1 px-2 rounded-lg font-bold text-[11px] transition-all cursor-pointer flex items-center justify-center gap-1" :class="advanceMode === 'PROPORTIONAL' ? 'bg-[#D7FF53] text-[#091315] shadow-xs' : 'text-slate-400 hover:text-white hover:bg-slate-800/60'">
                                    <span>⚖️ Proportional</span>
                                </button>
                                <button type="button" @click="setAdvanceMode('NONE')" class="py-1 px-2 rounded-lg font-bold text-[11px] transition-all cursor-pointer flex items-center justify-center gap-1" :class="advanceMode === 'NONE' ? 'bg-[#D7FF53] text-[#091315] shadow-xs' : 'text-slate-400 hover:text-white hover:bg-slate-800/60'">
                                    <span>None (₹0)</span>
                                </button>
                            </div>

                            <div class="bg-slate-950/60 p-2.5 rounded-xl border border-slate-800 space-y-2">
                                <div class="flex items-center justify-between gap-3">
                                    <label class="text-[11px] text-slate-300 font-medium">Advance to Deduct (₹):</label>
                                    <div class="relative w-36 sm:w-44">
                                        <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-400 font-bold font-mono">₹</span>
                                        <input type="number" step="1" min="0" :max="Math.min(getTotalAmount(), getAvailableAdvance())" x-model="manualAdvanceAmount" @input="advanceMode = 'CUSTOM'; calculateDueDate();" placeholder="0" class="w-full pl-6 pr-2.5 py-1 bg-slate-900 border border-slate-700 rounded-lg text-right font-mono font-bold text-xs text-[#D7FF53] focus:border-[#D7FF53] focus:ring-1 focus:ring-[#D7FF53] outline-hidden">
                                    </div>
                                </div>

                                <div class="flex items-center justify-between text-[10px] text-slate-400 pt-1.5 border-t border-slate-800/60 font-mono">
                                    <span>Remaining PO Advance for next invoices:</span>
                                    <span class="font-bold text-slate-200" x-text="'₹' + Number(getRemainingPoAdvance()).toLocaleString('en-IN')"></span>
                                </div>
                            </div>

                            <input type="hidden" name="advance_deduction_amount" :value="getAppliedAdvance()">

                            <div class="flex items-center justify-between text-[#D7FF53] pt-1">
                                <span class="font-semibold">Less Advance Deducted:</span>
                                <span class="font-bold font-mono text-[#D7FF53]" x-text="'- ₹' + Number(getAppliedAdvance()).toLocaleString('en-IN', {maximumFractionDigits: 0})"></span>
                            </div>
                        </div>

                        <div x-show="getAvailableAdvance() > 0" class="flex items-center justify-between pt-1 border-t border-slate-800 text-emerald-400 font-black">
                            <span class="text-xs uppercase tracking-wider">Net Balance Due on Invoice:</span>
                            <span class="text-base font-mono" x-text="'₹' + Number(getNetBalanceDue()).toLocaleString('en-IN', {maximumFractionDigits: 0})"></span>
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Invoice Notes / Bank Account Details</label>
                        <textarea name="notes" rows="2" placeholder="e.g. Bank: HDFC Bank • A/c No: ... • IFSC: ..." class="w-full p-2.5 border border-slate-300 rounded-xl text-xs">{{ old('notes') }}</textarea>
                    </div>

                    <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-2">
                        <div class="flex items-center justify-between">
                            <label class="block font-bold text-slate-700 text-xs">
                                📎 Supporting Invoice Document <span class="text-slate-400 font-normal">(Optional)</span>
                            </label>
                            <span class="text-[10px] text-slate-500 font-mono">PDF, JPG, PNG up to 25MB</span>
                        </div>
                        <div class="relative border-2 border-dashed border-slate-300 hover:border-slate-400 rounded-xl p-3 text-center transition-colors bg-white">
                            <input type="file" name="invoice_document" accept=".pdf,.jpg,.jpeg,.png,.webp" @change="selectedInvFile = $event.target.files[0] ? $event.target.files[0].name : null" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer z-10">
                            <div class="flex items-center justify-center gap-2 text-slate-600">
                                <span class="text-base">📄</span>
                                <span class="text-xs font-semibold" x-text="selectedInvFile ? selectedInvFile : 'Click or drag supporting invoice / e-way bill document here'"></span>
                            </div>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isNewInvoiceOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button
                            type="submit"
                            :disabled="isSubmitting || !materialSubtotal || parseFloat(materialSubtotal) <= 0"
                            class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] disabled:opacity-50 disabled:cursor-not-allowed rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer inline-flex items-center gap-1.5"
                        >
                            <span x-show="isSubmitting" class="vertix-submit-spinner"></span>
                            <span x-text="isSubmitting ? 'Generating...' : 'Generate Invoice'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- 8. Edit Tax Invoice Modal (Fixed material_subtotal + 0% GST + other_charges) -->
    <template x-teleport="body">
        <div x-show="isEditModalOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isEditModalOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-xl overflow-hidden max-h-[90vh] flex flex-col" x-data="editInvoiceForm()">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            ✏️
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Edit Tax Invoice</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono" x-text="'Editing: ' + (editInvoice.invoice_number || '')"></p>
                        </div>
                    </div>
                    <button type="button" @click="isEditModalOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors">✕</button>
                </div>

                <form :action="'/invoices/' + editInvoice.public_id + '/update'" method="POST" class="p-5 space-y-4 text-xs overflow-y-auto flex-1" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                    @csrf

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Customer Account</label>
                            <input type="text" :value="editInvoice.customer?.company_name" class="w-full px-3 py-2 border border-neutral-200 bg-neutral-100 rounded-xl font-bold" readonly>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Invoice Number *</label>
                            <input type="text" name="invoice_number" x-model="editInvoice.invoice_number" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Invoice Date *</label>
                            <input type="date" name="invoice_date" x-model="editInvoiceDate" @change="onEditInvoiceDateChange()" @input="onEditInvoiceDateChange()" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-bold text-neutral-700">Payment Due Date *</label>
                                <span class="text-[10px] font-bold px-1.5 py-0.5 rounded text-neutral-800 bg-neutral-100 border border-neutral-200" x-text="'Client Terms: ' + editCustomerCreditDays + 'D Credit'"></span>
                            </div>
                            <input type="date" name="due_date" x-model="editDueDate" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                            <div class="flex items-center gap-1 mt-1.5 overflow-x-auto py-0.5">
                                <button type="button" @click="applyEditPresetDays(0)" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border bg-neutral-100 hover:bg-neutral-200 text-neutral-700 border-neutral-200 cursor-pointer">0D Adv</button>
                                <button type="button" @click="applyEditPresetDays(15)" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border bg-neutral-100 hover:bg-neutral-200 text-neutral-700 border-neutral-200 cursor-pointer">15D</button>
                                <button type="button" @click="applyEditPresetDays(30)" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border bg-neutral-100 hover:bg-neutral-200 text-neutral-700 border-neutral-200 cursor-pointer">30D</button>
                                <button type="button" @click="applyEditPresetDays(45)" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border bg-neutral-100 hover:bg-neutral-200 text-neutral-700 border-neutral-200 cursor-pointer">45D</button>
                                <button type="button" @click="applyEditPresetDays(60)" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border bg-neutral-100 hover:bg-neutral-200 text-neutral-700 border-neutral-200 cursor-pointer">60D</button>
                                <button type="button" @click="onEditInvoiceDateChange()" class="px-1.5 py-0.5 rounded text-[10px] font-semibold border bg-amber-50 hover:bg-amber-100 text-amber-800 border-amber-200 cursor-pointer">Client Terms</button>
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Material Subtotal (₹) *</label>
                            <input type="number" step="0.01" min="0.01" name="material_subtotal" x-model="editSubtotal" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GST Tax Rate</label>
                            <select name="gst_rate" x-model="editGstRate" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                <option value="0">0% (Exempt)</option>
                                <option value="5">5% (Standard)</option>
                                <option value="12">12%</option>
                                <option value="18">18%</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight (₹)</label>
                            <input type="number" step="0.01" min="0" name="freight_amount" x-model="editFreight" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Other Charges (₹)</label>
                            <input type="number" step="0.01" min="0" name="other_charges" x-model="editOtherCharges" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Invoice Notes / Payment Instructions</label>
                        <textarea name="notes" x-model="editInvoice.notes" rows="2" class="w-full p-2.5 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden"></textarea>
                    </div>

                    <div class="p-3.5 bg-[#091315] rounded-2xl text-xs space-y-1">
                        <div class="flex items-center justify-between text-neutral-400">
                            <span>Taxable Base:</span>
                            <span class="font-bold text-white font-mono" x-text="'₹' + getEditTaxableSubtotal().toLocaleString('en-IN', {maximumFractionDigits: 2})"></span>
                        </div>
                        <div class="flex items-center justify-between text-neutral-400">
                            <span>GST Amount (<span x-text="editGstRate"></span>%):</span>
                            <span class="font-bold text-white font-mono" x-text="'₹' + getEditGstAmount().toLocaleString('en-IN', {maximumFractionDigits: 2})"></span>
                        </div>
                        <div class="flex items-center justify-between pt-2 border-t border-neutral-800 text-white font-black">
                            <span class="text-xs uppercase tracking-wider text-[#D7FF53]">Updated Total Invoice Value:</span>
                            <span class="text-base text-[#D7FF53] font-mono" x-text="'₹' + getEditTotalAmount().toLocaleString('en-IN', {maximumFractionDigits: 2})"></span>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isEditModalOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                        <button type="submit" :disabled="isSubmitting" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer disabled:opacity-60 inline-flex items-center gap-1.5">
                            <span x-show="isSubmitting" class="vertix-submit-spinner"></span>
                            <span x-text="isSubmitting ? 'Saving...' : 'Save Changes'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- 9. Payment Receipt Modal -->
    <template x-teleport="body">
        <div x-show="isNewReceiptOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewReceiptOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-lg overflow-hidden flex flex-col max-h-[92vh]" x-data="receiptModalForm()">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">
                            💰
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Payment Receipt</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Settles invoice & deducts customer outstanding</p>
                        </div>
                    </div>
                    <button type="button" @click="isNewReceiptOpen = false" class="text-neutral-400 hover:text-white cursor-pointer transition-colors">✕</button>
                </div>

                @if($unpaidInvoices->isEmpty())
                    <div class="p-8 text-center space-y-3 text-xs">
                        <div class="w-12 h-12 rounded-full bg-neutral-100 text-neutral-800 flex items-center justify-center text-xl mx-auto font-black">
                            ✓
                        </div>
                        <h4 class="font-black text-sm text-neutral-900">All Invoices Settled</h4>
                        <p class="text-neutral-500">There are no outstanding invoices awaiting payment.</p>
                    </div>
                @else
                    <form action="{{ route('invoices.receipt') }}" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
                        @csrf
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Select Invoice to Settle *</label>
                            <select name="invoice_id" x-model="selectedInvoicePublicId" @change="onInvoiceChange()" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden font-mono text-xs" required>
                                @foreach($unpaidInvoices as $inv)
                                    <option
                                        value="{{ $inv->public_id }}"
                                        data-balance="{{ $inv->adjusted_balance_due }}"
                                        data-original="{{ $inv->total_amount }}"
                                        data-debit="{{ $inv->total_debited_amount }}"
                                        data-credit="{{ $inv->total_credited_amount }}"
                                        data-adjusted="{{ $inv->adjusted_total_amount }}"
                                        data-received="{{ $inv->amount_received }}"
                                    >
                                        {{ $inv->invoice_number }} · {{ $inv->customer?->company_name ?? 'Client' }} (Receivable: {{ formatINR($inv->adjusted_balance_due) }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1.5 font-mono text-[11px]" x-show="selectedInvoiceBreakdown">
                            <div class="flex items-center justify-between text-neutral-600 font-bold">
                                <span>Original Invoice</span>
                                <span class="font-extrabold text-neutral-900" x-text="formatINR(selectedInvoiceBreakdown.original)"></span>
                            </div>
                            <template x-if="selectedInvoiceBreakdown.debit > 0">
                                <div class="flex items-center justify-between text-amber-800 font-bold">
                                    <span>+ Debit Notes</span>
                                    <span class="font-extrabold" x-text="'+' + formatINR(selectedInvoiceBreakdown.debit)"></span>
                                </div>
                            </template>
                            <template x-if="selectedInvoiceBreakdown.credit > 0">
                                <div class="flex items-center justify-between text-rose-700 font-bold">
                                    <span>- Credit Notes</span>
                                    <span class="font-extrabold" x-text="'-' + formatINR(selectedInvoiceBreakdown.credit)"></span>
                                </div>
                            </template>
                            <div class="flex items-center justify-between text-neutral-800 font-extrabold pt-1 border-t border-neutral-200">
                                <span>Adjusted Total</span>
                                <span x-text="formatINR(selectedInvoiceBreakdown.adjusted)"></span>
                            </div>
                            <div class="flex items-center justify-between text-emerald-700 font-bold">
                                <span>- Payments Received</span>
                                <span class="font-extrabold" x-text="'-' + formatINR(selectedInvoiceBreakdown.received)"></span>
                            </div>
                            <div class="flex items-center justify-between text-[#091315] font-black text-xs pt-1 border-t border-neutral-300">
                                <span class="uppercase tracking-wider">Remaining Receivable</span>
                                <span class="text-rose-600 font-black text-xs" x-text="formatINR(selectedInvoiceBreakdown.due)"></span>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label class="block font-bold text-neutral-700">Amount Received (₹) *</label>
                                    <span class="text-[10px] text-[#091315] font-bold" x-text="'Max: ₹' + Number(currentBalance).toLocaleString('en-IN')"></span>
                                </div>
                                <input type="number" step="0.01" name="amount_received" :max="currentBalance" x-model="receiptAmount" placeholder="e.g. 646500" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                            </div>
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Payment Date *</label>
                                <input type="date" name="receipt_date" value="{{ date('Y-m-d') }}" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                            </div>
                        </div>

                        <div x-show="parseFloat(receiptAmount) > parseFloat(currentBalance)" class="p-2.5 bg-rose-50 border border-rose-200 rounded-xl text-[11px] text-rose-700 font-bold flex items-center gap-1.5">
                            <span>⚠️ Amount received exceeds the invoice balance of ₹<span x-text="Number(currentBalance).toLocaleString('en-IN')"></span>.</span>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Payment Mode *</label>
                                <select name="payment_mode" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                    <option value="UPI" selected>UPI Transfer</option>
                                    <option value="NEFT">NEFT Bank Transfer</option>
                                    <option value="RTGS">RTGS Bank Transfer</option>
                                    <option value="CHEQUE">Cheque</option>
                                </select>
                            </div>
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Bank Reference No. / UTR</label>
                                <input type="text" name="reference_number" placeholder="e.g. UTR-HDFC-991823" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                            </div>
                        </div>

                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Remarks</label>
                            <input type="text" name="remarks" placeholder="e.g. Received full settlement against invoice" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                        </div>

                        <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                            <button type="button" @click="isNewReceiptOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                            <button
                                type="submit"
                                :disabled="isSubmitting || parseFloat(receiptAmount) > parseFloat(currentBalance) || !receiptAmount"
                                class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] disabled:opacity-50 disabled:cursor-not-allowed rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer inline-flex items-center gap-1.5"
                            >
                                <span x-show="isSubmitting" class="vertix-submit-spinner"></span>
                                <span x-text="isSubmitting ? 'Saving...' : 'Save Receipt & Settle'"></span>
                            </button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    </template>
</div>

<script>
    function invoicesPageApp() {
        return {
            isNewInvoiceOpen: {{ $errors->any() ? 'true' : 'false' }},
            isNewReceiptOpen: false,
            isEditModalOpen: false,
            editInvoice: {},
            editInvoiceDate: '',
            editDueDate: '',
            editSubtotal: '',
            editFreight: '',
            editOtherCharges: 0,
            editGstRate: 5.0,
            editCustomerCreditDays: 30,

            openNewInvoiceModal() {
                this.isNewInvoiceOpen = true;
            },

            openReceiptModal(invoicePublicId, balance) {
                this.isNewReceiptOpen = true;
                this.$nextTick(() => {
                    window.dispatchEvent(new CustomEvent('set-receipt-invoice', {
                        detail: { invoicePublicId: invoicePublicId, balance: balance }
                    }));
                    const select = document.querySelector('select[name="invoice_id"]');
                    if (select && invoicePublicId) {
                        select.value = invoicePublicId;
                        select.dispatchEvent(new Event('change'));
                    }
                });
            },

            openEditModal(invoice, gstRate) {
                this.editInvoice = invoice;
                this.editCustomerCreditDays = (invoice.customer && invoice.customer.payment_terms_days !== undefined && invoice.customer.payment_terms_days !== null)
                    ? parseInt(invoice.customer.payment_terms_days, 10)
                    : 30;
                this.editInvoiceDate = formatInputDate(invoice.invoice_date_formatted || invoice.invoice_date) || '{{ date("Y-m-d") }}';
                this.editDueDate = formatInputDate(invoice.due_date_formatted || invoice.due_date) || '{{ date("Y-m-d") }}';
                this.editSubtotal = Number(invoice.material_subtotal) > 0 ? Number(invoice.material_subtotal) : Number(invoice.subtotal);
                this.editFreight = Number(invoice.freight_amount ?? 0);
                this.editOtherCharges = Number(invoice.other_charges ?? 0);
                this.editGstRate = (gstRate !== null && gstRate !== undefined && gstRate !== '') ? Number(gstRate) : 5.0;
                this.isEditModalOpen = true;
            }
        }
    }

    function editInvoiceForm() {
        return {
            onEditInvoiceDateChange() {
                const baseDate = this.editInvoiceDate || '{{ date('Y-m-d') }}';
                const creditDays = this.editCustomerCreditDays !== undefined ? parseInt(this.editCustomerCreditDays, 10) : (this.editInvoice?.customer?.payment_terms_days ?? 30);
                this.editDueDate = window.addDaysToDateString ? window.addDaysToDateString(baseDate, creditDays) : baseDate;
            },
            applyEditPresetDays(days) {
                const baseDate = this.editInvoiceDate || '{{ date('Y-m-d') }}';
                this.editDueDate = window.addDaysToDateString ? window.addDaysToDateString(baseDate, days) : baseDate;
            },
            getEditTaxableSubtotal() {
                const mat = parseFloat(this.editSubtotal) || 0;
                const frt = parseFloat(this.editFreight) || 0;
                const oth = parseFloat(this.editOtherCharges) || 0;
                return mat + frt + oth;
            },
            getEditGstAmount() {
                const taxable = this.getEditTaxableSubtotal();
                const rate = (this.editGstRate !== '' && this.editGstRate !== null && this.editGstRate !== undefined) ? parseFloat(this.editGstRate) : 0;
                return taxable * (rate / 100);
            },
            getEditTotalAmount() {
                return this.getEditTaxableSubtotal() + this.getEditGstAmount();
            }
        }
    }

    function invoiceModalForm() {
        const shipmentDataList = @js($shipmentOptions);
        const customerOrdersMap = @js($customerOrdersData ?? []);
        const customersMap = @js($customersMap ?? []);
        const firstProdPublicId = '{{ $products->first()?->public_id ?? "" }}';
        const firstProdRate = {{ $products->first()?->standard_rate ?? 120 }};
        const initialInvoiceDate = '{{ date('Y-m-d') }}';

        return {
            shipmentList: shipmentDataList,
            customerOrdersMap: customerOrdersMap,
            customersMap: customersMap,
            selectedCustomerPublicId: '{{ $customers->first()?->public_id ?? "" }}',
            selectedShipmentPublicId: '',
            selectedShipment: null,
            shipmentItems: [],
            selectedInvFile: null,
            invoiceDate: initialInvoiceDate,
            dueDate: '',
            activeCreditDays: 30,
            creditTermsReason: '',
            directItems: [
                { product_public_id: firstProdPublicId, order_public_id: '', quantity: 5000, rate: firstProdRate }
            ],
            detectedPoNumbers: [],
            materialSubtotal: 0,
            gstRate: 5.0,
            freightAmount: '',
            otherCharges: '',
            freightMode: 'TO_PAY',
            manualAdvanceAmount: null,
            advanceMode: 'FULL',

            init() {
                this.recalculateDirectTotals();
                this.calculateDueDate();
            },

            getAvailableShipments() {
                if (!this.selectedCustomerPublicId) {
                    return this.shipmentList;
                }
                return this.shipmentList.filter(s => String(s.customer_public_id) === String(this.selectedCustomerPublicId));
            },

            getCustomerOrders() {
                if (!this.selectedCustomerPublicId) return [];
                return this.customerOrdersMap[this.selectedCustomerPublicId] || [];
            },

            onCustomerChange() {
                this.manualAdvanceAmount = null;
                this.advanceMode = 'FULL';
                if (this.selectedShipment && String(this.selectedShipment.customer_public_id) !== String(this.selectedCustomerPublicId)) {
                    this.selectedShipmentPublicId = '';
                    this.selectedShipment = null;
                    this.shipmentItems = [];
                    this.detectedPoNumbers = [];
                    this.recalculateDirectTotals();
                } else {
                    this.calculateDueDate();
                }
            },

            onShipmentChange() {
                this.manualAdvanceAmount = null;
                this.advanceMode = 'FULL';
                if (!this.selectedShipmentPublicId) {
                    this.selectedShipment = null;
                    this.shipmentItems = [];
                    this.detectedPoNumbers = [];
                    this.freightMode = 'TO_PAY';
                    this.freightAmount = '';
                    this.recalculateDirectTotals();
                    this.calculateDueDate();
                    return;
                }

                const found = this.shipmentList.find(s => s.public_id === this.selectedShipmentPublicId);
                if (found) {
                    this.selectedShipment = found;
                    this.selectedCustomerPublicId = found.customer_public_id;
                    this.freightMode = found.freight_payment_type;
                    this.freightAmount = (found.freight_payment_type === 'PAID' && found.freight_amount > 0) ? found.freight_amount : '';
                    this.shipmentItems = found.items.map(it => ({
                        ...it,
                        selected: it.remaining_amount > 0,
                    }));

                    this.recalculateFromShipmentItems();
                    this.calculateDueDate();
                }
            },

            recalculateFromShipmentItems() {
                let sub = 0;
                const poSet = new Set();

                this.shipmentItems.forEach(it => {
                    if (it.selected && it.remaining_amount > 0) {
                        sub += it.remaining_amount;
                        if (it.sales_order_number) {
                            poSet.add(it.sales_order_number);
                        }
                    }
                });

                this.materialSubtotal = sub;
                this.detectedPoNumbers = Array.from(poSet);
                this.calculateDueDate();
            },

            getSelectedCount() {
                return this.shipmentItems.filter(it => it.selected && it.remaining_amount > 0).length;
            },

            addDirectItemRow() {
                this.directItems.push({
                    product_public_id: firstProdPublicId,
                    order_public_id: '',
                    quantity: 1000,
                    rate: firstProdRate
                });
                this.recalculateDirectTotals();
            },

            removeDirectItemRow(idx) {
                if (this.directItems.length > 1) {
                    this.directItems.splice(idx, 1);
                    this.recalculateDirectTotals();
                }
            },

            onProductSelect(item, event) {
                const opt = event.target.selectedOptions[0];
                if (opt && opt.getAttribute('data-rate')) {
                    item.rate = parseFloat(opt.getAttribute('data-rate'));
                }
                this.recalculateDirectTotals();
            },

            recalculateDirectTotals() {
                if (this.selectedShipment) return;
                let total = 0;
                this.directItems.forEach(it => {
                    const q = parseFloat(it.quantity) || 0;
                    const r = parseFloat(it.rate) || 0;
                    total += (q * r);
                });
                this.materialSubtotal = total;
                this.calculateDueDate();
            },

            getTaxableSubtotal() {
                const mat = parseFloat(this.materialSubtotal) || 0;
                const frt = parseFloat(this.freightAmount) || 0;
                const oth = parseFloat(this.otherCharges) || 0;
                return mat + frt + oth;
            },

            getGstAmount() {
                const taxable = this.getTaxableSubtotal();
                const rate = (this.gstRate !== '' && this.gstRate !== null && this.gstRate !== undefined) ? parseFloat(this.gstRate) : 0;
                return taxable * (rate / 100);
            },

            getTotalAmount() {
                return this.getTaxableSubtotal() + this.getGstAmount();
            },

            getAvailableAdvance() {
                if (this.selectedShipment) {
                    return parseFloat(this.selectedShipment.unadjusted_advance) || 0;
                }
                let total = 0;
                const countedOrders = new Set();
                const ordersList = this.getCustomerOrders();
                this.directItems.forEach(it => {
                    if (it.order_public_id && !countedOrders.has(it.order_public_id)) {
                        countedOrders.add(it.order_public_id);
                        const ord = ordersList.find(o => String(o.public_id) === String(it.order_public_id));
                        if (ord) {
                            total += (parseFloat(ord.unadjusted_advance) || 0);
                        }
                    }
                });
                return total;
            },

            getProportionalAdvance() {
                const avail = this.getAvailableAdvance();
                if (avail <= 0) return 0;

                const currentMat = parseFloat(this.materialSubtotal) || 0;
                if (currentMat <= 0) return Math.round(avail / 2);

                if (this.selectedShipment) {
                    const totalOrderVal = parseFloat(this.selectedShipment.total_order_value) || 0;
                    if (totalOrderVal > 0 && currentMat < totalOrderVal) {
                        return Math.round(avail * (currentMat / totalOrderVal));
                    }
                    const shipMatVal = parseFloat(this.selectedShipment.material_value) || 0;
                    if (shipMatVal > 0 && currentMat < shipMatVal) {
                        return Math.round(avail * (currentMat / shipMatVal));
                    }
                }

                const ordersList = this.getCustomerOrders();
                let totalOrderVal = 0;
                this.directItems.forEach(it => {
                    if (it.order_public_id) {
                        const ord = ordersList.find(o => String(o.public_id) === String(it.order_public_id));
                        if (ord) totalOrderVal += (parseFloat(ord.total_amount) || 0);
                    }
                });
                if (totalOrderVal > 0 && currentMat < totalOrderVal) {
                    return Math.round(avail * (currentMat / totalOrderVal));
                }

                return Math.round(avail / 2);
            },

            setAdvanceMode(mode) {
                this.advanceMode = mode;
                const avail = this.getAvailableAdvance();
                const total = this.getTotalAmount();

                if (mode === 'FULL') {
                    this.manualAdvanceAmount = Math.min(total, avail);
                } else if (mode === 'PROPORTIONAL') {
                    this.manualAdvanceAmount = Math.min(total, this.getProportionalAdvance());
                } else if (mode === 'NONE') {
                    this.manualAdvanceAmount = 0;
                }
                this.calculateDueDate();
            },

            getAppliedAdvance() {
                const avail = this.getAvailableAdvance();
                if (avail <= 0) return 0;
                const total = this.getTotalAmount();

                if (this.manualAdvanceAmount === null || this.manualAdvanceAmount === '' || this.manualAdvanceAmount === undefined) {
                    return Math.min(total, avail);
                }
                const entered = parseFloat(this.manualAdvanceAmount) || 0;
                return Math.max(0, Math.min(entered, total, avail));
            },

            getRemainingPoAdvance() {
                return Math.max(0, this.getAvailableAdvance() - this.getAppliedAdvance());
            },

            getNetBalanceDue() {
                return Math.max(0, this.getTotalAmount() - this.getAppliedAdvance());
            },

            parseTermsString(term) {
                if (!term || typeof term !== 'string') return null;
                const str = term.trim().toLowerCase();

                if (str.includes('100% advance') || str.includes('immediate') || str.includes('cash on delivery') || str.includes('cod') || str.includes('advance payment') || str.includes('against delivery')) {
                    return 0;
                }

                const dayMatch = str.match(/(\d+)\s*(?:days?|day)/i);
                if (dayMatch && dayMatch[1]) {
                    return parseInt(dayMatch[1], 10);
                }

                const netMatch = str.match(/net\s*(\d+)/i);
                if (netMatch && netMatch[1]) {
                    return parseInt(netMatch[1], 10);
                }

                const numOnly = str.match(/^\d+$/);
                if (numOnly) {
                    return parseInt(numOnly[0], 10);
                }

                return null;
            },

            detectCreditDays() {
                const netDue = this.getNetBalanceDue();
                const appliedAdv = this.getAppliedAdvance();
                if (netDue <= 0 && appliedAdv > 0) {
                    return { days: 0, reason: '⚡ 100% Advance Settled' };
                }

                if (this.selectedShipment) {
                    if (this.selectedShipment.order_payment_terms) {
                        const parsed = this.parseTermsString(this.selectedShipment.order_payment_terms);
                        if (parsed !== null) {
                            return { days: parsed, reason: `PO Terms: ${this.selectedShipment.order_payment_terms}` };
                        }
                    }
                    const itemWithTerms = this.shipmentItems.find(it => it.selected && it.sales_order_payment_terms);
                    if (itemWithTerms && itemWithTerms.sales_order_payment_terms) {
                        const parsed = this.parseTermsString(itemWithTerms.sales_order_payment_terms);
                        if (parsed !== null) {
                            return { days: parsed, reason: `PO Terms: ${itemWithTerms.sales_order_payment_terms}` };
                        }
                    }
                } else {
                    const ordersList = this.getCustomerOrders();
                    for (const it of this.directItems) {
                        if (it.order_public_id) {
                            const ord = ordersList.find(o => String(o.public_id) === String(it.order_public_id));
                            if (ord && ord.payment_terms) {
                                const parsed = this.parseTermsString(ord.payment_terms);
                                if (parsed !== null) {
                                    return { days: parsed, reason: `PO Terms: ${ord.payment_terms}` };
                                }
                            }
                        }
                    }
                }

                const custKey = String(this.selectedCustomerPublicId || '');
                if (custKey && this.customersMap && this.customersMap[custKey]) {
                    const cust = this.customersMap[custKey];
                    const days = cust.payment_terms_days !== undefined && cust.payment_terms_days !== null ? parseInt(cust.payment_terms_days, 10) : 30;
                    return { days: days, reason: `Client Terms: ${days} Days Credit` };
                }

                return { days: 30, reason: 'Default (30 Days Credit)' };
            },

            calculateDueDate() {
                const { days, reason } = this.detectCreditDays();
                this.activeCreditDays = days;
                this.creditTermsReason = reason;
                const baseDate = this.invoiceDate || '{{ date('Y-m-d') }}';
                this.dueDate = window.addDaysToDateString ? window.addDaysToDateString(baseDate, days) : baseDate;
            },

            applyPresetDays(days, reason = null) {
                this.activeCreditDays = days;
                this.creditTermsReason = reason || `${days} Days Credit`;
                const baseDate = this.invoiceDate || '{{ date('Y-m-d') }}';
                this.dueDate = window.addDaysToDateString ? window.addDaysToDateString(baseDate, days) : baseDate;
            },

            onInvoiceDateChange() {
                const baseDate = this.invoiceDate || '{{ date('Y-m-d') }}';
                this.dueDate = window.addDaysToDateString ? window.addDaysToDateString(baseDate, this.activeCreditDays) : baseDate;
            },

            applyCustomerDefaultDays() {
                this.calculateDueDate();
            }
        }
    }

    function receiptModalForm() {
        const firstUnpaid = {{ $unpaidInvoices->first()?->adjusted_balance_due ?? 0 }};
        return {
            selectedInvoicePublicId: '{{ $unpaidInvoices->first()?->public_id ?? "" }}',
            currentBalance: firstUnpaid,
            receiptAmount: '',
            selectedInvoiceBreakdown: null,
            init() {
                this.updateBreakdown();
                window.addEventListener('set-receipt-invoice', (e) => {
                    if (e.detail && e.detail.invoicePublicId) {
                        this.selectedInvoicePublicId = String(e.detail.invoicePublicId);
                        this.currentBalance = parseFloat(e.detail.balance || 0);
                        this.receiptAmount = '';
                        this.$nextTick(() => {
                            this.updateBreakdown();
                        });
                    }
                });
            },
            onInvoiceChange() {
                this.updateBreakdown();
            },
            updateBreakdown() {
                const selectElem = document.querySelector('select[name="invoice_id"]');
                const opt = selectElem ? selectElem.selectedOptions[0] : null;
                if (opt) {
                    this.currentBalance = parseFloat(opt.getAttribute('data-balance') || 0);
                    this.selectedInvoiceBreakdown = {
                        original: parseFloat(opt.getAttribute('data-original') || 0),
                        debit: parseFloat(opt.getAttribute('data-debit') || 0),
                        credit: parseFloat(opt.getAttribute('data-credit') || 0),
                        adjusted: parseFloat(opt.getAttribute('data-adjusted') || 0),
                        received: parseFloat(opt.getAttribute('data-received') || 0),
                        due: parseFloat(opt.getAttribute('data-balance') || 0),
                    };
                }
            },
            formatINR(val) {
                return '₹' + Number(val || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }
        }
    }
</script>
@endsection
