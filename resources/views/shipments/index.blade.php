@extends('layouts.app')

@section('title', 'Commercial Shipments & LR Dispatch')

@section('content')
@php
    $shipmentModalPayloads = [];
    foreach ($shipments as $s) {
        $shipmentModalPayloads[$s->public_id] = [
            'public_id' => $s->public_id,
            'update_url' => route('shipments.update', $s),
            'lr_url' => $s->lr_url,
            'shipment_number' => $s->shipment_number,
            'transporter' => $s->transporter,
            'transporter_public_id' => $s->transporterAccount?->public_id ?? '',
            'lr_number' => $s->lr_number,
            'vehicle_number' => $s->vehicle_number,
            'destination' => $s->destination,
            'shipment_date_formatted' => $s->shipment_date_formatted,
            'freight_payment_type' => $s->freight_payment_type ?: 'TO_PAY',
            'freight_amount' => $s->freight_amount !== null ? (float) $s->freight_amount : '',
            'status' => $s->status,
            'notes' => $s->notes,
            'linked_invoice_public_ids' => $s->invoices->pluck('public_id')->values()->all(),
        ];
    }

    $transporterLookup = $transporters->map(fn ($t) => [
        'public_id' => $t->public_id,
        'name' => $t->transporter_name,
        'gst' => $t->transporter_id_gst,
    ])->values()->all();
@endphp

<div class="space-y-6 pb-12" x-data="shipmentsPageApp()">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-600 border border-neutral-200/80 font-mono uppercase tracking-wider">Logistics</span>
                <span class="text-xs text-neutral-300">·</span>
                <span class="text-xs text-neutral-500 font-medium">{{ $statusCounts['ALL'] ?? $shipments->total() }} Total Dispatches</span>
            </div>
            <div class="flex items-center gap-3">
                <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center font-black text-base shrink-0 shadow-xs border border-neutral-800 font-display">
                    🚚
                </div>
                <div>
                    <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Shipments</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">
                        Road transport consignments with LR copies, invoice links, transporter attribution, and PAID / TO PAY freight accounting.
                    </p>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            <a
                href="{{ route('transporters.index') }}"
                class="flex items-center gap-1.5 px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all"
            >
                <span>🚛</span>
                <span>Transporters</span>
            </a>
            @can('create', \App\Models\CommercialShipment::class)
                <button
                    type="button"
                    @click="openNewShipmentModal('SCHEDULED')"
                    class="flex items-center gap-1.5 px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all cursor-pointer active:scale-95"
                >
                    <span>📅</span>
                    <span>Schedule Shipment</span>
                </button>
                <button
                    type="button"
                    @click="openNewShipmentModal('DISPATCHED')"
                    class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer active:scale-95"
                >
                    <span>+</span>
                    <span>Dispatch Material (Create LR)</span>
                </button>
            @endcan
        </div>
    </div>

    <!-- Rule Alert Banner -->
    <div class="bg-[#F3FED4]/60 border border-[#D7FF53] rounded-2xl sm:rounded-3xl p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-neutral-900">
        <div class="flex items-center gap-3">
            <span class="text-xl">🚚</span>
            <div>
                <span class="font-extrabold block font-display">Freight Terms & Multi-PO Dispatch:</span>
                <span class="text-neutral-700">Select <b>PAID</b> (adds freight to consignment value) or <b>TO PAY</b> (collected by transporter at destination). Link registered transporters for automated Transport Ledger accounting.</span>
            </div>
        </div>
        <span class="text-xs font-bold px-3 py-1 rounded-full bg-white text-[#091315] border border-neutral-200/80 font-mono self-start sm:self-auto shadow-2xs">
            {{ count($availableItems) }} Unshipped Line Items
        </span>
    </div>

    <!-- Status Filter Pills & Server-Side Search / Client Filter Toolbar -->
    <div class="bg-white p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] space-y-4">
        <div class="flex items-center gap-1.5 flex-wrap">
            @php
                $pillDefs = [
                    'ALL' => ['label' => 'All Consignments', 'count' => $statusCounts['ALL'] ?? 0, 'badge' => 'bg-neutral-200 text-neutral-700'],
                    'SCHEDULED' => ['label' => '📅 Scheduled', 'count' => $statusCounts['SCHEDULED'] ?? 0, 'badge' => 'bg-amber-100 text-amber-800'],
                    'DISPATCHED' => ['label' => '📦 Dispatched', 'count' => $statusCounts['DISPATCHED'] ?? 0, 'badge' => 'bg-indigo-100 text-indigo-800'],
                    'IN_TRANSIT' => ['label' => '🚚 In Transit', 'count' => $statusCounts['IN_TRANSIT'] ?? 0, 'badge' => 'bg-blue-100 text-blue-800'],
                    'DELIVERED' => ['label' => '✓ Delivered', 'count' => $statusCounts['DELIVERED'] ?? 0, 'badge' => 'bg-emerald-100 text-emerald-800'],
                ];
            @endphp
            @foreach($pillDefs as $stKey => $pill)
                @php
                    $isCurrentPill = ($statusFilter ?: 'ALL') === $stKey;
                    $pillUrl = route('shipments.index', array_filter([
                        'search' => $search !== '' ? $search : null,
                        'customer_id' => $resolvedCustomer?->public_id,
                        'status' => $stKey !== 'ALL' ? $stKey : null,
                    ]));
                @endphp
                <a
                    href="{{ $pillUrl }}"
                    class="px-3.5 py-2 rounded-full text-xs font-bold transition-all flex items-center gap-1.5 font-display {{ $isCurrentPill ? 'bg-[#091315] text-[#D7FF53] shadow-xs' : 'bg-[#F5F6F8] text-neutral-600 hover:text-neutral-900 border border-neutral-200/80' }}"
                >
                    <span>{{ $pill['label'] }}</span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-mono {{ $isCurrentPill ? 'bg-neutral-800 text-[#D7FF53]' : $pill['badge'] }}">{{ $pill['count'] }}</span>
                </a>
            @endforeach
        </div>

        <form method="GET" action="{{ route('shipments.index') }}" class="flex flex-col md:flex-row items-stretch md:items-center gap-3 text-xs">
            @if($statusFilter && $statusFilter !== 'ALL')
                <input type="hidden" name="status" value="{{ $statusFilter }}">
            @endif

            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-neutral-400">🔍</span>
                <input
                    type="text"
                    name="search"
                    value="{{ $search }}"
                    placeholder="Search LR, shipment #, transporter, customer, PO, product, or invoice..."
                    class="w-full pl-9 pr-8 py-2.5 rounded-xl bg-[#F5F6F8] border border-neutral-200/80 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-[#091315] transition-all placeholder:text-neutral-400"
                >
                @if($search !== '')
                    <a href="{{ route('shipments.index', array_filter(['status' => $statusFilter !== 'ALL' ? $statusFilter : null, 'customer_id' => $resolvedCustomer?->public_id])) }}" class="absolute inset-y-0 right-0 pr-3 flex items-center text-neutral-400 hover:text-neutral-700">✕</a>
                @endif
            </div>

            <select
                name="customer_id"
                onchange="this.form.submit()"
                class="px-3.5 py-2.5 rounded-xl bg-[#F5F6F8] border border-neutral-200/80 font-bold text-neutral-700 focus:bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden cursor-pointer md:w-64"
            >
                <option value="ALL">All Clients</option>
                @foreach($customers as $c)
                    <option value="{{ $c->public_id }}" {{ $resolvedCustomer && $resolvedCustomer->id === $c->id ? 'selected' : '' }}>
                        {{ $c->company_name }}
                    </option>
                @endforeach
            </select>

            <div class="flex items-center gap-2 shrink-0">
                <button type="submit" class="px-4 py-2.5 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black transition-all cursor-pointer">
                    Apply Filters
                </button>
                @if($search !== '' || ($statusFilter && $statusFilter !== 'ALL') || $resolvedCustomer)
                    <a href="{{ route('shipments.index') }}" class="px-3 py-2.5 rounded-xl text-xs font-semibold text-neutral-500 hover:text-neutral-800 hover:bg-neutral-100 transition-all">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- CARD-ONLY LOGISTICS CONSIGNMENT LAYOUT -->
    <div class="space-y-4">
        @forelse($shipments as $s)
            @php
                $orders = $s->getDistinctOrders();
                $totalKg = (float) $s->items->sum('quantity');
                $distinctCustomers = $orders->map(fn ($o) => $o->customer)->filter()->unique('id');
                if ($distinctCustomers->isEmpty() && $s->salesOrder?->customer) {
                    $distinctCustomers = collect([$s->salesOrder->customer]);
                }
                $carrierName = $s->transporterAccount?->transporter_name ?: ($s->transporter ?: 'Awaiting Carrier');
                $statusBadgeClass = match ($s->status) {
                    'DELIVERED' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                    'IN_TRANSIT' => 'bg-blue-50 text-blue-700 border-blue-200',
                    'SCHEDULED' => 'bg-amber-100/90 text-amber-900 border-amber-300',
                    'DISPATCHED' => 'bg-indigo-50 text-indigo-700 border-indigo-200',
                    default => 'bg-neutral-100 text-neutral-700 border-neutral-200',
                };
            @endphp

            <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:border-neutral-400 transition-all overflow-hidden">
                <!-- Top Summary Strip -->
                <div class="p-4 sm:px-6 bg-[#F5F6F8]/80 border-b border-neutral-200/60 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-10 h-10 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center text-base shrink-0 border border-neutral-800">
                            {{ $s->status === 'SCHEDULED' ? '📅' : '🚚' }}
                        </div>
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="font-mono font-black text-sm text-neutral-900">{{ $s->shipment_number }}</span>
                                @if($s->lr_number)
                                    <span class="px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-mono font-black text-[11px]">
                                        LR: {{ $s->lr_number }}
                                    </span>
                                @else
                                    <span class="px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200 font-bold text-[10px]">
                                        ⏳ Awaiting LR
                                    </span>
                                @endif
                                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider border {{ $statusBadgeClass }}">
                                    @if($s->status === 'DELIVERED') ✓ Delivered
                                    @elseif($s->status === 'IN_TRANSIT') ⚡ In Transit
                                    @elseif($s->status === 'SCHEDULED') 📅 Scheduled
                                    @elseif($s->status === 'DISPATCHED') 📦 Dispatched
                                    @else {{ $s->status }}
                                    @endif
                                </span>
                            </div>
                            <div class="flex items-center gap-2 text-xs text-neutral-500 mt-0.5 flex-wrap">
                                <span>{{ $s->status === 'SCHEDULED' ? 'Planned: ' : 'Dispatched: ' }}<b class="text-neutral-800">{{ $s->shipment_date?->format('d M Y') ?? '—' }}</b></span>
                                <span>·</span>
                                @if($s->transporterAccount)
                                    <a href="{{ route('transporters.show', $s->transporterAccount) }}" class="font-bold text-neutral-900 hover:underline">
                                        {{ $carrierName }}
                                    </a>
                                @else
                                    <span class="font-bold text-neutral-800">{{ $carrierName }}</span>
                                @endif
                                @if($s->vehicle_number)
                                    <span>·</span>
                                    <span class="font-mono text-[11px] text-neutral-600">{{ $s->vehicle_number }}</span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 flex-wrap shrink-0">
                        @if($s->lr_url)
                            <a
                                href="{{ route('shipments.lr', $s) }}"
                                target="_blank"
                                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full text-xs font-bold text-purple-900 bg-purple-50 hover:bg-purple-100 border border-purple-200 shadow-2xs transition-colors"
                            >
                                <span>📄</span>
                                <span>View LR Copy</span>
                            </a>
                        @else
                            <span class="px-3 py-1.5 rounded-full text-[11px] text-neutral-400 bg-white border border-neutral-200 italic">No LR copy uploaded</span>
                        @endif
                    </div>
                </div>

                <!-- Card Body: Horizontal Grid -->
                <div class="p-4 sm:p-6 grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
                    <!-- Consignee, Orders & Route -->
                    <div class="lg:col-span-4 space-y-2.5">
                        <div>
                            <span class="text-[10px] uppercase tracking-wider font-bold text-neutral-400 font-mono block">Consignee & Route</span>
                            <div class="flex items-center gap-1.5 flex-wrap mt-0.5">
                                @forelse($distinctCustomers as $cust)
                                    <a href="{{ route('customers.show', $cust) }}" class="font-black text-sm text-neutral-900 hover:underline font-display">
                                        {{ $cust->company_name }}
                                    </a>@if(!$loop->last)<span class="text-neutral-400">,</span>@endif
                                @empty
                                    <span class="font-black text-sm text-neutral-900 font-display">{{ $s->customer_names }}</span>
                                @endforelse
                            </div>
                            <div class="text-xs text-neutral-600 flex items-center gap-1.5 mt-1">
                                <span class="text-neutral-400">Destination:</span>
                                <span class="font-bold text-neutral-900">{{ $s->destination ?: 'Consignee Hub' }}</span>
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5 flex-wrap">
                            @forelse($orders as $ord)
                                <span class="px-2 py-0.5 rounded-lg bg-[#F5F6F8] text-neutral-700 font-mono font-bold text-[10px] border border-neutral-200/80">
                                    PO: {{ $ord->order_number }}
                                </span>
                            @empty
                                @if($s->salesOrder)
                                    <span class="px-2 py-0.5 rounded-lg bg-[#F5F6F8] text-neutral-700 font-mono font-bold text-[10px] border border-neutral-200/80">
                                        PO: {{ $s->salesOrder->order_number }}
                                    </span>
                                @endif
                            @endforelse
                        </div>
                    </div>

                    <!-- Dispatched Cargo -->
                    <div class="lg:col-span-3 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="text-[10px] uppercase tracking-wider font-bold text-neutral-500 font-mono">Dispatched Cargo</span>
                            <span class="px-2 py-0.5 rounded-full bg-[#091315] text-[#D7FF53] text-[10px] font-black font-mono">
                                {{ number_format($totalKg) }} KG
                            </span>
                        </div>
                        <div class="space-y-1 max-h-24 overflow-y-auto pr-1">
                            @forelse($s->items as $it)
                                <div class="flex items-center justify-between text-xs text-neutral-700 gap-2">
                                    <span class="truncate font-medium">{{ $it->salesOrderItem?->product?->product_name ?? 'Commercial Item' }}</span>
                                    <span class="font-mono font-bold text-neutral-900 shrink-0">{{ number_format((float) $it->quantity) }} kg</span>
                                </div>
                            @empty
                                <span class="text-xs text-neutral-400 italic">Commercial goods</span>
                            @endforelse
                        </div>
                    </div>

                    <!-- Linked Invoices (Sec 9.1) -->
                    <div class="lg:col-span-3 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 space-y-2">
                        <span class="text-[10px] uppercase tracking-wider font-bold text-neutral-500 font-mono block">Linked Tax Invoices</span>
                        @if($s->invoices->isNotEmpty())
                            <div class="space-y-1.5">
                                @foreach($s->invoices as $inv)
                                    <div class="flex items-center justify-between gap-2 bg-white px-2.5 py-1.5 rounded-xl border border-neutral-200/80 text-xs">
                                        <div class="min-w-0">
                                            <a href="{{ route('invoices.index', ['q' => $inv->invoice_number]) }}" class="font-mono font-bold text-neutral-900 hover:underline block truncate">
                                                {{ $inv->invoice_number }}
                                            </a>
                                            <span class="text-[10px] text-neutral-500 font-mono">{{ formatINR($inv->total_amount) }} · {{ $inv->status }}</span>
                                        </div>
                                        <a href="{{ route('invoices.pdf', $inv) }}" target="_blank" class="px-2 py-1 rounded-lg bg-[#091315] text-[#D7FF53] font-bold text-[10px] shrink-0 hover:bg-black">
                                            PDF
                                        </a>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="flex items-center gap-2 bg-white px-3 py-2 rounded-xl border border-dashed border-neutral-300 text-xs text-neutral-500 font-semibold">
                                <span>🧾</span>
                                <span>Not Invoiced Yet</span>
                            </div>
                        @endif
                    </div>

                    <!-- Consignment Value & Freight Terms -->
                    <div class="lg:col-span-2 flex lg:flex-col justify-between lg:items-end gap-3 text-left lg:text-right">
                        <div>
                            <span class="text-[10px] text-neutral-400 uppercase font-bold font-mono block">Consignment Value</span>
                            <span class="font-black text-neutral-900 text-base font-display">{{ formatINR($s->total_consignment_value) }}</span>
                        </div>
                        <div>
                            <span class="text-[10px] text-neutral-400 uppercase font-bold font-mono block">Freight Terms</span>
                            @if($s->freight_payment_type === 'PAID')
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-black bg-emerald-100 text-emerald-800 border border-emerald-200 mt-0.5">
                                    PAID ({{ formatINR($s->freight_amount) }})
                                </span>
                            @else
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-black bg-amber-100 text-amber-800 border border-amber-200 mt-0.5">
                                    TO PAY{{ (float) $s->freight_amount > 0 ? ' ('.formatINR($s->freight_amount).')' : '' }}
                                </span>
                            @endif
                        </div>
                    </div>
                </div>

                <!-- Card Footer: Actions -->
                <div class="px-4 sm:px-6 py-3 bg-[#F5F6F8]/60 border-t border-neutral-100 flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2 flex-wrap">
                        @if($s->status === 'SCHEDULED')
                            @can('update', $s)
                                <button
                                    type="button"
                                    @click="openConfirmDispatchModal('{{ $s->public_id }}')"
                                    class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs font-black text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all active:scale-95 cursor-pointer"
                                >
                                    <span>🚀</span>
                                    <span>Confirm Dispatch</span>
                                </button>
                            @endcan
                        @elseif(in_array($s->status, ['DISPATCHED', 'IN_TRANSIT'], true))
                            @can('update', $s)
                                <form action="{{ route('shipments.status', $s) }}" method="POST" class="inline-block">
                                    @csrf
                                    <input type="hidden" name="status" value="DELIVERED">
                                    <button
                                        type="submit"
                                        class="inline-flex items-center gap-1 px-3 py-1.5 rounded-full text-xs font-bold text-emerald-800 bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 shadow-2xs transition-colors cursor-pointer"
                                    >
                                        <span>✓</span>
                                        <span>Mark Delivered</span>
                                    </button>
                                </form>
                            @endcan
                        @endif

                        @if($s->notes)
                            <span class="text-[11px] text-neutral-500 truncate max-w-md" title="{{ $s->notes }}">📝 {{ $s->notes }}</span>
                        @endif
                    </div>

                    <div class="flex items-center gap-2">
                        @can('update', $s)
                            <button
                                type="button"
                                @click="openEditModal('{{ $s->public_id }}')"
                                class="px-3.5 py-1.5 rounded-full text-xs font-bold text-neutral-800 bg-white hover:bg-neutral-100 border border-neutral-200 shadow-2xs transition-colors cursor-pointer"
                            >
                                ✏️ Edit
                            </button>
                        @endcan

                        @can('delete', $s)
                            <form action="{{ route('shipments.destroy', $s) }}" method="POST" onsubmit="return confirm('Are you sure you want to delete shipment {{ $s->lr_number ?: $s->shipment_number }}? This will automatically restore dispatched quantities back to the PO.');">
                                @csrf
                                <button
                                    type="submit"
                                    class="px-3 py-1.5 rounded-full text-rose-600 bg-white hover:bg-rose-50 border border-rose-200 shadow-2xs transition-colors cursor-pointer text-xs font-bold"
                                    title="Delete and restore balances"
                                >
                                    🗑️ Delete
                                </button>
                            </form>
                        @endcan
                    </div>
                </div>
            </div>
        @empty
            <div class="bg-white p-12 rounded-3xl border border-dashed border-neutral-200 text-center space-y-3">
                <div class="w-12 h-12 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center text-xl mx-auto">🚚</div>
                <h4 class="font-bold text-neutral-900 font-display">No Consignments Found</h4>
                <p class="text-xs text-neutral-500 max-w-md mx-auto">
                    @if($search !== '' || ($statusFilter && $statusFilter !== 'ALL') || $resolvedCustomer)
                        No shipments match your current search or filters.
                    @else
                        Click "+ Dispatch Material (Create LR)" to record your first transport consignment.
                    @endif
                </p>
            </div>
        @endforelse
    </div>

    <!-- Pagination -->
    <x-pagination :paginator="$shipments" label="shipments" />

    <!-- Create Shipment Modal -->
    <template x-teleport="body">
        <div x-show="isNewShipmentOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isNewShipmentOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-3xl overflow-hidden max-h-[92vh] flex flex-col text-xs">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center text-lg font-bold" x-text="shipmentMode === 'SCHEDULED' ? '📅' : '🚚'"></div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display" x-text="shipmentMode === 'SCHEDULED' ? 'Schedule Future Shipment (Planning)' : 'Dispatch Material & Create LR'"></h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono" x-text="shipmentMode === 'SCHEDULED' ? 'Reserve PO balance for agreed dispatch date • Assign LR on gate-out' : 'Combine items across POs • Link Transporter & Invoices'"></p>
                        </div>
                    </div>
                    <button type="button" @click="isNewShipmentOpen = false" class="text-neutral-400 hover:text-white cursor-pointer">✕</button>
                </div>

                @if(empty($availableItems))
                    <div class="p-8 text-center space-y-3 text-xs">
                        <div class="w-12 h-12 rounded-full bg-amber-100 text-amber-700 flex items-center justify-center text-xl mx-auto font-black">✓</div>
                        <h4 class="font-black text-sm text-neutral-900">No Open POs with Pending Balance</h4>
                        <p class="text-neutral-500">All Purchase Orders have been 100% fully delivered. To dispatch new material, create a new Sales Order first.</p>
                        <div class="pt-2">
                            <a href="{{ route('orders.index') }}" class="px-4 py-2 rounded-full text-xs font-bold text-white bg-[#091315] inline-block">+ Go to Sales Orders</a>
                        </div>
                    </div>
                @else
                    <form action="{{ route('shipments.store') }}" method="POST" enctype="multipart/form-data" class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1" x-data="{ selectedLrFile: null, newTransporterPublicId: '', newTransporterName: '' }">
                        @csrf
                        <input type="hidden" name="status" :value="shipmentMode">

                        <!-- Workflow Mode Switcher -->
                        <div class="p-1 bg-[#F5F6F8] rounded-2xl flex items-center gap-1 border border-neutral-200/80">
                            <button
                                type="button"
                                @click="shipmentMode = 'DISPATCHED'"
                                :class="shipmentMode === 'DISPATCHED' ? 'bg-white text-neutral-900 shadow-xs font-extrabold' : 'text-neutral-600 hover:text-neutral-900 font-semibold'"
                                class="flex-1 py-2 px-3 rounded-xl text-xs transition-all flex items-center justify-center gap-2 cursor-pointer"
                            >
                                <span>🚚</span>
                                <span>Dispatch Now (With LR)</span>
                            </button>
                            <button
                                type="button"
                                @click="shipmentMode = 'SCHEDULED'"
                                :class="shipmentMode === 'SCHEDULED' ? 'bg-[#091315] text-[#D7FF53] shadow-xs font-extrabold' : 'text-neutral-600 hover:text-neutral-900 font-semibold'"
                                class="flex-1 py-2 px-3 rounded-xl text-xs transition-all flex items-center justify-center gap-2 cursor-pointer"
                            >
                                <span>📅</span>
                                <span>Schedule Future (Planning)</span>
                            </button>
                        </div>

                        <!-- Registered Transporter Selection + LR -->
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Registered Transporter (Directory)</label>
                                <select
                                    name="transporter_id"
                                    x-model="newTransporterPublicId"
                                    @change="const m = transportersList.find(t => t.public_id === newTransporterPublicId); if (m) newTransporterName = m.name;"
                                    class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold text-neutral-900 focus:ring-2 focus:ring-[#091315] focus:outline-hidden"
                                >
                                    <option value="">-- Select from Directory or enter below --</option>
                                    @foreach($transporters as $t)
                                        <option value="{{ $t->public_id }}">{{ $t->transporter_name }} {{ $t->city ? "({$t->city})" : '' }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">
                                    Transporter Name <span x-show="shipmentMode === 'DISPATCHED' && !newTransporterPublicId">*</span>
                                </label>
                                <input
                                    type="text"
                                    name="transporter"
                                    x-model="newTransporterName"
                                    :placeholder="shipmentMode === 'SCHEDULED' ? 'TBD or Carrier Name' : 'Carrier name (auto-filled when selected)'"
                                    class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold text-neutral-900 focus:ring-2 focus:ring-[#091315] focus:outline-hidden"
                                    :required="shipmentMode === 'DISPATCHED' && !newTransporterPublicId"
                                >
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-4 gap-3">
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">
                                    LR / Bilty No. <span x-show="shipmentMode === 'DISPATCHED'">*</span>
                                </label>
                                <input type="text" name="lr_number" :placeholder="shipmentMode === 'SCHEDULED' ? 'Optional' : 'e.g. LR-2026-001'" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold focus:ring-2 focus:ring-[#091315] focus:outline-hidden" :required="shipmentMode === 'DISPATCHED'">
                            </div>
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1" x-text="shipmentMode === 'SCHEDULED' ? 'Planned Date *' : 'Dispatch Date *'"></label>
                                <input type="date" name="shipment_date" value="{{ date('Y-m-d') }}" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden" required>
                            </div>
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Vehicle No.</label>
                                <input type="text" name="vehicle_number" placeholder="GJ-04-XX-1234" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                            </div>
                            <div>
                                <label class="block font-bold text-neutral-700 mb-1">Destination</label>
                                <input type="text" name="destination" placeholder="Customer Godown / City" class="w-full px-3 py-2 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                            </div>
                        </div>

                        <!-- Freight Payment Type (TO PAY vs PAID) -->
                        <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-2.5">
                            <div class="flex items-center justify-between">
                                <label class="block font-black text-neutral-900">Freight Payment Mode *</label>
                                <span class="text-[11px] text-neutral-500 font-semibold">Who pays the transporter freight?</span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label class="flex items-center gap-2.5 p-2.5 rounded-xl border cursor-pointer transition-all" :class="freightPaymentType === 'TO_PAY' ? 'bg-amber-50 border-amber-300 ring-2 ring-amber-400/20' : 'bg-white border-neutral-200'">
                                    <input type="radio" name="freight_payment_type" value="TO_PAY" x-model="freightPaymentType" class="text-amber-600">
                                    <div>
                                        <span class="font-bold text-neutral-900 block">🚚 TO PAY</span>
                                        <span class="text-[10px] text-neutral-500">Freight collected from customer at destination</span>
                                    </div>
                                </label>

                                <label class="flex items-center gap-2.5 p-2.5 rounded-xl border cursor-pointer transition-all" :class="freightPaymentType === 'PAID' ? 'bg-emerald-50 border-emerald-300 ring-2 ring-emerald-400/20' : 'bg-white border-neutral-200'">
                                    <input type="radio" name="freight_payment_type" value="PAID" x-model="freightPaymentType" class="text-emerald-600">
                                    <div>
                                        <span class="font-bold text-neutral-900 block">🟢 PAID (Prepaid)</span>
                                        <span class="text-[10px] text-neutral-500">Freight paid by us & added to consignment value</span>
                                    </div>
                                </label>
                            </div>

                            <div class="pt-2 border-t border-neutral-200/80">
                                <label class="block font-bold text-neutral-800 mb-1">
                                    Freight Amount (₹) <span x-show="freightPaymentType === 'PAID'">*</span>
                                    <span x-show="freightPaymentType === 'TO_PAY'" class="text-neutral-400 font-normal">(Optional — record if billed on transporter ledger)</span>
                                </label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    name="freight_amount"
                                    x-model="freightAmount"
                                    placeholder="e.g. 15000"
                                    class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold bg-white text-neutral-900 focus:ring-2 focus:ring-[#091315] focus:outline-hidden"
                                    :required="freightPaymentType === 'PAID'"
                                >
                            </div>
                        </div>

                        <!-- Transport / LR Document Upload -->
                        <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-2">
                            <div class="flex items-center justify-between">
                                <label class="block font-bold text-neutral-800 text-xs">Transport / LR Document</label>
                                <span class="text-[10px] font-mono text-neutral-500">PDF, JPG, PNG, WEBP, GIF (Max 25 MB)</span>
                            </div>
                            <div class="flex items-center gap-3 flex-wrap">
                                <label class="px-4 py-2 bg-white hover:bg-neutral-50 text-neutral-800 border border-neutral-300 rounded-xl font-bold text-xs cursor-pointer shadow-2xs inline-flex items-center gap-1.5 transition-all">
                                    <span>📎</span>
                                    <span>Choose File</span>
                                    <input
                                        type="file"
                                        name="lr_document"
                                        accept=".pdf,.jpg,.jpeg,.png,.webp,.gif,image/*"
                                        class="hidden"
                                        @change="selectedLrFile = $event.target.files[0]"
                                    >
                                </label>
                                <template x-if="selectedLrFile">
                                    <div class="flex items-center gap-2 bg-white px-3 py-1.5 rounded-xl border border-neutral-200 text-xs shadow-2xs">
                                        <span class="font-mono text-neutral-700 font-bold truncate max-w-[220px]" x-text="selectedLrFile.name"></span>
                                        <span class="text-[10px] text-neutral-400 font-mono" x-text="'(' + (selectedLrFile.size / 1024 / 1024).toFixed(2) + ' MB)'"></span>
                                        <button type="button" @click="selectedLrFile = null; $el.closest('.p-3\\.5').querySelector('input[type=file]').value = ''" class="text-neutral-400 hover:text-rose-600 font-bold ml-1 cursor-pointer">✕</button>
                                    </div>
                                </template>
                                <template x-if="!selectedLrFile">
                                    <span class="text-[11px] text-neutral-400 italic">No file selected (optional)</span>
                                </template>
                            </div>
                        </div>

                        <!-- Optional Link Invoices -->
                        @if($invoicesList->isNotEmpty())
                            <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-2">
                                <label class="block font-bold text-neutral-800 text-xs">Link Existing Tax Invoice(s) (Optional)</label>
                                <select name="invoice_ids[]" multiple class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl text-xs max-h-28 focus:ring-2 focus:ring-[#091315] focus:outline-hidden">
                                    @foreach($invoicesList as $inv)
                                        <option value="{{ $inv->public_id }}">
                                            {{ $inv->invoice_number }} — {{ $inv->customer?->company_name ?? 'Client' }} ({{ formatINR($inv->total_amount) }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        @endif

                        <!-- Multi-Item / Multi-PO Dispatch Section -->
                        <div class="space-y-3 pt-1">
                            <div class="flex items-center justify-between">
                                <div>
                                    <span class="font-black text-sm text-neutral-900 block font-display">Dispatch Line Items</span>
                                    <span class="text-[11px] text-neutral-500">Pick line items from open POs and enter dispatch quantity</span>
                                </div>
                                <button
                                    type="button"
                                    @click="addShipmentItemRow()"
                                    class="px-3 py-1.5 rounded-full text-xs font-bold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] cursor-pointer"
                                >
                                    + Add PO Item
                                </button>
                            </div>

                            <div class="space-y-2.5">
                                <template x-for="(item, idx) in newShipmentItems" :key="idx">
                                    <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                                        <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 items-end">
                                            <div class="sm:col-span-8">
                                                <label class="block font-bold text-neutral-700 mb-1" x-text="'Item #' + (idx + 1) + ' — Select PO & Product'"></label>
                                                <select
                                                    :name="'items[' + idx + '][sales_order_item_id]'"
                                                    x-model="item.sales_order_item_id"
                                                    @change="onItemSelect(item)"
                                                    class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl font-medium"
                                                    required
                                                >
                                                    @foreach($availableItems as $av)
                                                        <option value="{{ $av['id'] }}" data-balance="{{ $av['balance_qty'] }}" data-rate="{{ $av['rate'] }}">
                                                            {{ $av['label'] }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>

                                            <div class="sm:col-span-3">
                                                <div class="flex items-center justify-between mb-1">
                                                    <label class="block font-bold text-neutral-700">Qty (KG) *</label>
                                                    <span class="text-[10px] text-amber-700 font-bold" x-text="'Max: ' + (item.maxBalance || 0)"></span>
                                                </div>
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    :name="'items[' + idx + '][quantity]'"
                                                    x-model="item.quantity"
                                                    :max="item.maxBalance"
                                                    placeholder="e.g. 5000"
                                                    class="w-full px-2.5 py-2 border border-neutral-200 bg-white rounded-xl font-bold"
                                                    required
                                                >
                                            </div>

                                            <div class="sm:col-span-1 flex justify-end sm:justify-center pb-1">
                                                <button
                                                    type="button"
                                                    x-show="newShipmentItems.length > 1"
                                                    @click="removeShipmentItemRow(idx)"
                                                    class="w-7 h-7 rounded-lg bg-rose-100 hover:bg-rose-200 text-rose-700 flex items-center justify-center font-black text-xs cursor-pointer"
                                                    title="Remove Item"
                                                >✕</button>
                                            </div>
                                        </div>

                                        <div class="flex justify-between items-center pt-1.5 text-[11px] text-neutral-500 font-semibold">
                                            <span>Rate: ₹<span x-text="item.rate || 0"></span>/KG</span>
                                            <span>Line Value: <b class="text-neutral-900" x-text="'₹' + (((parseFloat(item.quantity) || 0) * (parseFloat(item.rate) || 0))).toLocaleString('en-IN')"></b></span>
                                        </div>

                                        <div x-show="parseFloat(item.quantity) > parseFloat(item.maxBalance)" class="mt-2 p-2 bg-rose-50 border border-rose-200 rounded-xl text-[11px] text-rose-700 font-bold">
                                            ⚠️ Quantity cannot exceed available balance of <span x-text="item.maxBalance"></span> KG.
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <!-- Live Total Breakdown -->
                        <div class="p-3.5 bg-[#091315] text-white rounded-2xl space-y-1.5 text-xs">
                            <div class="flex items-center justify-between text-neutral-400 font-medium">
                                <span>Total Consignment Weight:</span>
                                <span class="font-bold text-white" x-text="calculateTotalWeight().toLocaleString('en-IN') + ' KG'"></span>
                            </div>
                            <div class="flex items-center justify-between text-neutral-400 font-medium">
                                <span>Material Value (Products):</span>
                                <span class="font-bold text-white" x-text="'₹' + calculateMaterialValue().toLocaleString('en-IN')"></span>
                            </div>
                            <div class="flex items-center justify-between text-neutral-400 font-medium">
                                <span>Freight (<span x-text="freightPaymentType === 'PAID' ? 'PAID' : 'TO PAY'"></span>):</span>
                                <span class="font-bold" :class="freightPaymentType === 'PAID' ? 'text-emerald-400' : 'text-amber-400'" x-text="freightPaymentType === 'PAID' ? '+ ₹' + (parseFloat(freightAmount) || 0).toLocaleString('en-IN') : 'TO PAY (₹0 added)'"></span>
                            </div>
                            <div class="flex items-center justify-between pt-2 border-t border-neutral-800 text-white font-black">
                                <span class="text-xs uppercase tracking-wider text-[#D7FF53]">Total Consignment Value:</span>
                                <span class="text-base text-[#D7FF53]" x-text="'₹' + calculateTotalConsignmentValue().toLocaleString('en-IN')"></span>
                            </div>
                        </div>

                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Notes / Driver Details</label>
                            <textarea name="notes" rows="2" placeholder="Driver contact, godown door delivery instructions..." class="w-full p-2.5 border border-neutral-200 rounded-xl focus:ring-2 focus:ring-[#091315] focus:outline-hidden"></textarea>
                        </div>

                        <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                            <button type="button" @click="isNewShipmentOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full transition-colors cursor-pointer">Cancel</button>
                            <button
                                type="submit"
                                :disabled="hasInvalidQuantities()"
                                class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] disabled:opacity-50 disabled:cursor-not-allowed rounded-full shadow-2xs border border-[#c8f043] transition-all cursor-pointer"
                            >
                                <span x-text="shipmentMode === 'SCHEDULED' ? '📅 Save Scheduled Shipment' : '🚚 Dispatch & Create LR'"></span>
                            </button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    </template>

    <!-- Confirm Dispatch Modal -->
    <template x-teleport="body">
        <div x-show="isConfirmDispatchOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isConfirmDispatchOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-xl overflow-hidden flex flex-col max-h-[92vh] text-xs">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center text-lg font-bold">🚀</div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Confirm Dispatch & Assign LR</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono" x-text="'Shipment: ' + (confirmShipment.shipment_number || '')"></p>
                        </div>
                    </div>
                    <button type="button" @click="isConfirmDispatchOpen = false" class="text-neutral-400 hover:text-white cursor-pointer">✕</button>
                </div>

                <form :action="confirmShipment.update_url || '#'" method="POST" enctype="multipart/form-data" class="p-4 sm:p-5 space-y-4 text-xs overflow-y-auto flex-1" x-data="{ selectedConfirmDoc: null }">
                    @csrf
                    <input type="hidden" name="status" value="DISPATCHED">

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Registered Transporter</label>
                            <select
                                name="transporter_id"
                                x-model="confirmTransporterPublicId"
                                @change="const m = transportersList.find(t => t.public_id === confirmTransporterPublicId); if (m) confirmTransporter = m.name;"
                                class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold text-neutral-900"
                            >
                                <option value="">-- Directory / Custom --</option>
                                @foreach($transporters as $t)
                                    <option value="{{ $t->public_id }}">{{ $t->transporter_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Transporter / Carrier *</label>
                            <input type="text" name="transporter" x-model="confirmTransporter" placeholder="e.g. Mahalakshmi Transport" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold text-neutral-900" :required="!confirmTransporterPublicId">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">LR / Bilty Number *</label>
                            <input type="text" name="lr_number" x-model="confirmLrNumber" placeholder="e.g. 2632801254" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Dispatch Date *</label>
                            <input type="date" name="shipment_date" x-model="confirmDispatchDate" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-medium" required>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Vehicle No.</label>
                            <input type="text" name="vehicle_number" x-model="confirmVehicle" placeholder="GJ-04-XX-1234" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Destination</label>
                        <input type="text" name="destination" x-model="confirmDestination" placeholder="Consignee Godown" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                    </div>

                    <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight Mode *</label>
                            <select name="freight_payment_type" x-model="confirmFreightType" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="TO_PAY">TO PAY (Destination)</option>
                                <option value="PAID">PAID (Prepaid)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight Amount (₹)</label>
                            <input type="number" step="0.01" min="0" name="freight_amount" x-model="confirmFreightAmount" placeholder="e.g. 12000" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                        </div>
                    </div>

                    <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-2">
                        <label class="block font-bold text-neutral-800 text-xs">Attach LR / Bilty Document Copy</label>
                        <div class="flex items-center gap-3">
                            <label class="px-4 py-2 bg-white hover:bg-neutral-50 text-neutral-800 border border-neutral-300 rounded-xl font-bold text-xs cursor-pointer shadow-2xs inline-flex items-center gap-1.5">
                                <span>📎</span>
                                <span>Choose LR Copy</span>
                                <input type="file" name="lr_document" accept=".pdf,.jpg,.jpeg,.png,.webp,.gif,image/*" class="hidden" @change="selectedConfirmDoc = $event.target.files[0]">
                            </label>
                            <template x-if="selectedConfirmDoc">
                                <span class="font-mono text-neutral-700 font-bold truncate max-w-[200px]" x-text="selectedConfirmDoc.name"></span>
                            </template>
                            <template x-if="!selectedConfirmDoc">
                                <span class="text-[11px] text-neutral-400 italic">Optional (Can upload later)</span>
                            </template>
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Notes</label>
                        <textarea name="notes" x-model="confirmNotes" rows="2" class="w-full p-2.5 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isConfirmDispatchOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer">🚀 Confirm Dispatch Now</button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Edit Shipment Modal -->
    <template x-teleport="body">
        <div x-show="isEditModalOpen" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="isEditModalOpen = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 w-full max-w-xl overflow-hidden flex flex-col max-h-[92vh]">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">🚚</div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Edit Shipment & LR Copy</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono" x-text="(editShipment.shipment_number || '') + (editShipment.lr_number ? ' · LR: ' + editShipment.lr_number : '')"></p>
                        </div>
                    </div>
                    <button type="button" @click="isEditModalOpen = false" class="text-neutral-400 hover:text-white cursor-pointer">✕</button>
                </div>

                <form :action="editShipment.update_url || '#'" method="POST" enctype="multipart/form-data" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1">
                    @csrf
                    <input type="hidden" name="sync_invoices" value="1">

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Registered Transporter</label>
                            <select
                                name="transporter_id"
                                x-model="editShipment.transporter_public_id"
                                @change="const m = transportersList.find(t => t.public_id === editShipment.transporter_public_id); if (m) editShipment.transporter = m.name;"
                                class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold"
                            >
                                <option value="">-- Custom / Unlinked --</option>
                                @foreach($transporters as $t)
                                    <option value="{{ $t->public_id }}">{{ $t->transporter_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Transporter Name *</label>
                            <input type="text" name="transporter" x-model="editShipment.transporter" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold" :required="!editShipment.transporter_public_id">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">LR / Bilty Number</label>
                            <input type="text" name="lr_number" x-model="editShipment.lr_number" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Dispatch Date *</label>
                            <input type="date" name="shipment_date" x-model="editShipmentDate" class="w-full px-3 py-2 border border-neutral-200 rounded-xl" required>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight Mode *</label>
                            <select name="freight_payment_type" x-model="editShipment.freight_payment_type" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="TO_PAY">TO PAY (Destination)</option>
                                <option value="PAID">PAID (Prepaid)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Freight Amount (₹)</label>
                            <input type="number" step="0.01" min="0" name="freight_amount" x-model="editShipment.freight_amount" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Status</label>
                            <select name="status" x-model="editShipment.status" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="SCHEDULED">Scheduled</option>
                                <option value="DISPATCHED">Dispatched</option>
                                <option value="IN_TRANSIT">In Transit</option>
                                <option value="DELIVERED">Delivered</option>
                                <option value="CONFIRMED">Confirmed</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Vehicle No.</label>
                            <input type="text" name="vehicle_number" x-model="editShipment.vehicle_number" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Destination</label>
                            <input type="text" name="destination" x-model="editShipment.destination" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    @if($invoicesList->isNotEmpty())
                        <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1.5">
                            <label class="block font-bold text-neutral-800">Linked Tax Invoice(s)</label>
                            <select name="invoice_ids[]" multiple x-model="editShipment.linked_invoice_public_ids" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl text-xs max-h-28">
                                @foreach($invoicesList as $inv)
                                    <option value="{{ $inv->public_id }}">
                                        {{ $inv->invoice_number }} — {{ $inv->customer?->company_name ?? 'Client' }} ({{ formatINR($inv->total_amount) }})
                                    </option>
                                @endforeach
                            </select>
                            <p class="text-[10px] text-neutral-500">Hold Ctrl/Cmd to link or unlink multiple invoices.</p>
                        </div>
                    @endif

                    <!-- Update LR File -->
                    <div class="p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                        <label class="block font-bold text-neutral-800 mb-1">📎 Replace / Upload LR Document</label>
                        <input
                            type="file"
                            name="lr_document"
                            accept=".pdf,.jpg,.jpeg,.png,.webp,.gif,image/*"
                            class="w-full text-xs text-neutral-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-[#091315] file:text-white hover:file:bg-neutral-800 cursor-pointer"
                        >
                        <div x-show="editShipment.lr_url" class="pt-1.5">
                            <a :href="editShipment.lr_url" target="_blank" class="text-neutral-900 font-bold text-[11px] underline">
                                View Current Uploaded LR Copy →
                            </a>
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Notes</label>
                        <textarea name="notes" x-model="editShipment.notes" rows="2" class="w-full p-2.5 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex justify-end gap-2">
                        <button type="button" @click="isEditModalOpen = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function shipmentsPageApp() {
        const availableList = @js($availableItems);
        const shipmentPayloads = @js($shipmentModalPayloads);
        const transportersList = @js($transporterLookup);

        return {
            shipmentMode: 'DISPATCHED',
            isNewShipmentOpen: false,
            isEditModalOpen: false,
            isConfirmDispatchOpen: false,
            confirmShipment: {},
            confirmDispatchDate: '{{ date("Y-m-d") }}',
            confirmTransporterPublicId: '',
            confirmTransporter: '',
            confirmLrNumber: '',
            confirmVehicle: '',
            confirmDestination: '',
            confirmFreightType: 'TO_PAY',
            confirmFreightAmount: '',
            confirmNotes: '',
            editShipment: {},
            editShipmentDate: '',
            freightPaymentType: 'TO_PAY',
            freightAmount: '',
            newShipmentItems: [],
            availableList: availableList,
            transportersList: transportersList,
            openNewShipmentModal(mode = 'DISPATCHED') {
                this.shipmentMode = mode;
                this.freightPaymentType = 'TO_PAY';
                this.freightAmount = '';
                if (this.availableList.length > 0) {
                    const first = this.availableList[0];
                    this.newShipmentItems = [
                        { sales_order_item_id: first.id, quantity: Math.min(5000, first.balance_qty), maxBalance: first.balance_qty, rate: first.rate }
                    ];
                } else {
                    this.newShipmentItems = [];
                }
                this.isNewShipmentOpen = true;
            },
            openConfirmDispatchModal(publicId) {
                const s = shipmentPayloads[publicId] || {};
                this.confirmShipment = Object.assign({}, s);
                this.confirmDispatchDate = formatInputDate(s.shipment_date_formatted) || '{{ date("Y-m-d") }}';
                this.confirmTransporterPublicId = s.transporter_public_id || '';
                this.confirmTransporter = (s.transporter && s.transporter !== 'TBD (To Be Decided)' && s.transporter !== 'TBD') ? s.transporter : '';
                this.confirmLrNumber = s.lr_number || '';
                this.confirmVehicle = s.vehicle_number || '';
                this.confirmDestination = s.destination || '';
                this.confirmFreightType = s.freight_payment_type || 'TO_PAY';
                this.confirmFreightAmount = s.freight_amount || '';
                this.confirmNotes = s.notes || '';
                this.isConfirmDispatchOpen = true;
            },
            addShipmentItemRow() {
                if (this.availableList.length > 0) {
                    const first = this.availableList[0];
                    this.newShipmentItems.push({
                        sales_order_item_id: first.id,
                        quantity: Math.min(1000, first.balance_qty),
                        maxBalance: first.balance_qty,
                        rate: first.rate
                    });
                }
            },
            removeShipmentItemRow(idx) {
                if (this.newShipmentItems.length > 1) {
                    this.newShipmentItems.splice(idx, 1);
                }
            },
            onItemSelect(item) {
                const found = this.availableList.find(av => av.id == item.sales_order_item_id);
                if (found) {
                    item.maxBalance = found.balance_qty;
                    item.rate = found.rate;
                    if (parseFloat(item.quantity) > found.balance_qty) {
                        item.quantity = found.balance_qty;
                    }
                }
            },
            calculateTotalWeight() {
                return this.newShipmentItems.reduce((sum, it) => sum + (parseFloat(it.quantity) || 0), 0);
            },
            calculateMaterialValue() {
                return this.newShipmentItems.reduce((sum, it) => sum + ((parseFloat(it.quantity) || 0) * (parseFloat(it.rate) || 0)), 0);
            },
            calculateTotalConsignmentValue() {
                const matVal = this.calculateMaterialValue();
                const frt = (this.freightPaymentType === 'PAID') ? (parseFloat(this.freightAmount) || 0) : 0;
                return matVal + frt;
            },
            hasInvalidQuantities() {
                if (this.newShipmentItems.length === 0) return true;
                if (this.freightPaymentType === 'PAID' && (this.freightAmount === '' || parseFloat(this.freightAmount) < 0)) return true;
                return this.newShipmentItems.some(it => !it.quantity || parseFloat(it.quantity) <= 0 || parseFloat(it.quantity) > parseFloat(it.maxBalance));
            },
            openEditModal(publicId) {
                const s = shipmentPayloads[publicId] || {};
                this.editShipment = Object.assign({}, s, {
                    linked_invoice_public_ids: Array.isArray(s.linked_invoice_public_ids) ? [...s.linked_invoice_public_ids] : []
                });
                this.editShipmentDate = formatInputDate(s.shipment_date_formatted) || '{{ date("Y-m-d") }}';
                this.isEditModalOpen = true;
            }
        }
    }
</script>
@endsection
