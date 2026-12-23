@extends('layouts.app')

@section('title', $transporter->transporter_name . ' — Transport Profile')

@section('content')
<div class="space-y-6 pb-12">
    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div class="flex items-start gap-3.5 min-w-0">
            <div class="w-12 h-12 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center font-black text-lg shrink-0 border border-neutral-800 font-display">
                {{ strtoupper(substr($transporter->transporter_name, 0, 2)) }}
            </div>
            <div class="min-w-0">
                <div class="flex items-center gap-2 flex-wrap mb-1">
                    <a href="{{ route('transporters.index') }}" class="text-xs font-bold text-neutral-500 hover:text-neutral-900">← Transporters</a>
                    <span class="text-neutral-300">·</span>
                    @if($transporter->transporter_code)
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80 font-mono">
                            {{ $transporter->transporter_code }}
                        </span>
                    @endif
                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border {{ $transporter->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-neutral-100 text-neutral-500 border-neutral-200' }}">
                        {{ $transporter->is_active ? 'Active Partner' : 'Inactive' }}
                    </span>
                </div>
                <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display truncate">{{ $transporter->transporter_name }}</h2>
                <p class="text-xs text-neutral-500 mt-0.5">
                    📍 {{ $transporter->city ?: '—' }}{{ $transporter->state ? ', '.$transporter->state : '' }}
                    @if($transporter->branch_address)
                        · {{ $transporter->branch_address }}
                    @endif
                </p>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap shrink-0">
            <a
                href="{{ route('transporters.ledger', $transporter) }}"
                class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all"
            >
                <span>📒</span>
                <span>Transport Ledger</span>
            </a>
            <a
                href="{{ route('transporters.index') }}"
                class="px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 transition-all"
            >
                All Transporters
            </a>
        </div>
    </div>

    <!-- Financial Summary Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Total Shipments</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ number_format($totalShipmentsCount) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Opening Balance</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ formatINR($transporter->opening_balance ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Freight Billed</span>
            <p class="text-xl font-black text-amber-700 font-display mt-0.5">{{ formatINR($totalFreightCharged) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Payments & Adj.</span>
            <p class="text-xl font-black text-emerald-600 font-display mt-0.5">{{ formatINR($totalPayments) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Current Payable</span>
            <p class="text-xl font-black font-display mt-0.5 {{ $currentBalance > 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                {{ formatINR($currentBalance) }}
            </p>
        </div>
    </div>

    <!-- Provider Profile Details -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-5 shadow-2xs space-y-3 text-xs">
            <h3 class="font-black text-sm text-neutral-900 font-display flex items-center gap-2">
                <span>📞</span> Contact & Operations
            </h3>
            <div class="space-y-2 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60">
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Contact Person</span>
                    <span class="font-bold text-neutral-900">{{ $transporter->contact_person ?: '—' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Phone & Email</span>
                    <span class="text-neutral-800 block">{{ $transporter->phone ?: 'No phone' }}</span>
                    <span class="text-neutral-600 block">{{ $transporter->email ?: 'No email' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Operating Areas</span>
                    <span class="text-neutral-800 font-medium">{{ $transporter->operating_areas ?: 'Not specified' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Vehicle Types</span>
                    <span class="text-neutral-800 font-medium">{{ $transporter->vehicle_types ?: 'Not specified' }}</span>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-5 shadow-2xs space-y-3 text-xs">
            <h3 class="font-black text-sm text-neutral-900 font-display flex items-center gap-2">
                <span>🪪</span> Tax & Registration
            </h3>
            <div class="space-y-2 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60">
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">GSTIN / Transporter ID</span>
                    <span class="font-mono font-bold text-neutral-900">{{ $transporter->transporter_id_gst ?: '—' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">PAN Number</span>
                    <span class="font-mono font-bold text-neutral-800">{{ $transporter->pan_number ?: '—' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Registration Number</span>
                    <span class="font-mono text-neutral-800">{{ $transporter->registration_number ?: '—' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Branch Address</span>
                    <span class="text-neutral-700">{{ $transporter->branch_address ?: '—' }}</span>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-5 shadow-2xs space-y-3 text-xs">
            <h3 class="font-black text-sm text-neutral-900 font-display flex items-center gap-2">
                <span>🏦</span> Bank & Settlement Account
            </h3>
            <div class="space-y-2 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60">
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Bank Name</span>
                    <span class="font-bold text-neutral-900">{{ $transporter->bank_name ?: '—' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Account Number</span>
                    <span class="font-mono font-bold text-neutral-800">{{ $transporter->account_number ?: '—' }}</span>
                </div>
                <div>
                    <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">IFSC Code</span>
                    <span class="font-mono font-bold text-neutral-800">{{ $transporter->ifsc_code ?: '—' }}</span>
                </div>
            </div>
            <div class="pt-1">
                <a href="{{ route('transporters.ledger', $transporter) }}" class="inline-flex items-center gap-1.5 text-xs font-extrabold text-[#091315] hover:underline">
                    <span>Open Full Freight Ledger & Record Payment →</span>
                </a>
            </div>
        </div>
    </div>

    <!-- Shipment History Filters -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-5 shadow-2xs space-y-3">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h3 class="font-black text-base text-neutral-900 font-display">Shipment History</h3>
                <p class="text-xs text-neutral-500">Filter consignments handled by {{ $transporter->transporter_name }} by client, date range, or status.</p>
            </div>
            <span class="text-xs font-mono font-bold text-neutral-500">{{ $shipments->total() }} matching shipment(s)</span>
        </div>

        <form method="GET" action="{{ route('transporters.show', $transporter) }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 text-xs">
            <div>
                <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">Client</label>
                <select name="customer_id" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-800">
                    <option value="ALL">All Clients</option>
                    @foreach($customers as $c)
                        <option value="{{ $c->public_id }}" {{ $resolvedCustomer && $resolvedCustomer->id === $c->id ? 'selected' : '' }}>
                            {{ $c->company_name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">From Date</label>
                <input type="date" name="from" value="{{ $fromDate }}" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl">
            </div>

            <div>
                <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">To Date</label>
                <input type="date" name="to" value="{{ $toDate }}" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl">
            </div>

            <div>
                <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">Status</label>
                <select name="status" class="w-full px-3 py-2 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-800">
                    <option value="ALL" {{ $statusFilter === 'ALL' ? 'selected' : '' }}>All Statuses</option>
                    <option value="SCHEDULED" {{ $statusFilter === 'SCHEDULED' ? 'selected' : '' }}>Scheduled</option>
                    <option value="DISPATCHED" {{ $statusFilter === 'DISPATCHED' ? 'selected' : '' }}>Dispatched</option>
                    <option value="IN_TRANSIT" {{ $statusFilter === 'IN_TRANSIT' ? 'selected' : '' }}>In Transit</option>
                    <option value="DELIVERED" {{ $statusFilter === 'DELIVERED' ? 'selected' : '' }}>Delivered</option>
                </select>
            </div>

            <div class="flex items-end gap-2">
                <button type="submit" class="flex-1 px-4 py-2 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black cursor-pointer">
                    Filter
                </button>
                @if($resolvedCustomer || $fromDate !== '' || $toDate !== '' || ($statusFilter !== '' && $statusFilter !== 'ALL'))
                    <a href="{{ route('transporters.show', $transporter) }}" class="px-3 py-2 rounded-xl text-xs font-semibold text-neutral-600 bg-[#F5F6F8] hover:bg-neutral-200">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- Shipment History Cards (Zero Tables) -->
    @if($shipments->isEmpty())
        <div class="p-10 text-center bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 space-y-2">
            <div class="text-2xl">🚚</div>
            <h4 class="font-bold text-sm text-neutral-900 font-display">No Shipments Recorded</h4>
            <p class="text-xs text-neutral-500">No shipments match the selected filters for {{ $transporter->transporter_name }}.</p>
        </div>
    @else
        <div class="space-y-3.5">
            @foreach($shipments as $s)
                @php
                    $orders = $s->getDistinctOrders();
                    $distinctCustomers = $orders->map(fn ($o) => $o->customer)->filter()->unique('id');
                    if ($distinctCustomers->isEmpty() && $s->salesOrder?->customer) {
                        $distinctCustomers = collect([$s->salesOrder->customer]);
                    }
                    $totalKg = (float) $s->items->sum('quantity');
                @endphp
                <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-5 shadow-2xs hover:border-neutral-400 transition-all">
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-center text-xs">
                        <!-- Shipment & LR -->
                        <div class="lg:col-span-3 space-y-1">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="font-mono font-black text-sm text-neutral-900">{{ $s->shipment_number }}</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] border border-neutral-200 text-neutral-700">
                                    {{ $s->status }}
                                </span>
                            </div>
                            <div class="text-neutral-500">
                                Date: <b class="text-neutral-800">{{ $s->shipment_date?->format('d M Y') ?? '—' }}</b>
                            </div>
                            <div class="flex items-center gap-2 flex-wrap">
                                @if($s->lr_number)
                                    <span class="font-mono font-bold text-amber-700">LR: {{ $s->lr_number }}</span>
                                @endif
                                @if($s->lr_url)
                                    <a href="{{ route('shipments.lr', $s) }}" target="_blank" class="px-2 py-0.5 rounded-full bg-purple-50 text-purple-900 border border-purple-200 font-bold text-[10px] hover:bg-purple-100">
                                        📄 View LR
                                    </a>
                                @endif
                            </div>
                        </div>

                        <!-- Associated Client(s) -->
                        <div class="lg:col-span-3 space-y-1">
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Client & Route</span>
                            <div class="flex items-center gap-1.5 flex-wrap">
                                @forelse($distinctCustomers as $cust)
                                    <a href="{{ route('customers.show', $cust) }}" class="font-bold text-neutral-900 hover:underline">
                                        {{ $cust->company_name }}
                                    </a>@if(!$loop->last)<span class="text-neutral-400">,</span>@endif
                                @empty
                                    <span class="font-bold text-neutral-800">{{ $s->customer_names }}</span>
                                @endforelse
                            </div>
                            <div class="text-[11px] text-neutral-500">
                                To: <span class="font-semibold text-neutral-700">{{ $s->destination ?: 'Consignee Hub' }}</span> · {{ number_format($totalKg) }} KG
                            </div>
                        </div>

                        <!-- Linked Invoices -->
                        <div class="lg:col-span-4 space-y-1">
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Associated Invoices</span>
                            @if($s->invoices->isNotEmpty())
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach($s->invoices as $inv)
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl bg-[#F5F6F8] border border-neutral-200/80 font-mono text-[11px]">
                                            <a href="{{ route('invoices.index', ['q' => $inv->invoice_number]) }}" class="font-bold text-neutral-900 hover:underline">
                                                {{ $inv->invoice_number }}
                                            </a>
                                            <a href="{{ route('invoices.pdf', $inv) }}" target="_blank" class="text-[10px] font-bold text-blue-700 hover:underline">PDF</a>
                                        </span>
                                    @endforeach
                                </div>
                            @else
                                <span class="inline-block px-2.5 py-1 rounded-xl bg-[#F5F6F8] border border-dashed border-neutral-300 text-neutral-500 font-semibold text-[11px]">
                                    Not Invoiced Yet
                                </span>
                            @endif
                        </div>

                        <!-- Freight -->
                        <div class="lg:col-span-2 lg:text-right space-y-1">
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Freight</span>
                            <span class="font-black text-sm text-neutral-900 block font-display">{{ formatINR($s->freight_amount ?? 0) }}</span>
                            <span class="inline-block px-2 py-0.5 rounded-full text-[10px] font-bold {{ $s->freight_payment_type === 'PAID' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">
                                {{ $s->freight_payment_type === 'PAID' ? 'PAID' : 'TO PAY' }}
                            </span>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <x-pagination :paginator="$shipments" label="shipments" />
    @endif
</div>
@endsection
