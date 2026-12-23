@extends('layouts.app')

@section('title', $transporter->transporter_name . ' — Transport Ledger')

@section('content')
<div class="space-y-6 pb-12" x-data="{ showPaymentModal: false, entryType: 'PAYMENT' }">
    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div>
            <div class="flex items-center gap-2 flex-wrap mb-1">
                <a href="{{ route('transporters.show', $transporter) }}" class="text-xs font-bold text-neutral-500 hover:text-neutral-900">← {{ $transporter->transporter_name }}</a>
                <span class="text-neutral-300">·</span>
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80 font-mono uppercase">Transport Ledger</span>
            </div>
            <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">{{ $transporter->transporter_name }} — Freight Ledger</h2>
            <p class="text-xs text-neutral-500 mt-0.5">
                Chronological statement of freight charges, payments, adjustments, and running payable balance.
            </p>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap shrink-0">
            <a
                href="{{ route('transporters.ledger.export', [$transporter] + request()->query()) }}"
                class="px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all flex items-center gap-1.5"
            >
                <span>📥</span>
                <span>Export CSV</span>
            </a>

            @can('recordPayment', $transporter)
                <button
                    type="button"
                    @click="entryType = 'PAYMENT'; showPaymentModal = true"
                    class="px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer active:scale-95"
                >
                    + Record Payment / Adjustment
                </button>
            @endcan
        </div>
    </div>

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Opening Balance</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ formatINR($openingBalance) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Freight Charges (Window)</span>
            <p class="text-xl font-black text-amber-700 font-display mt-0.5">+ {{ formatINR($totalFreight) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Payments & Adj. (Window)</span>
            <p class="text-xl font-black text-emerald-600 font-display mt-0.5">- {{ formatINR($totalPaid) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Closing Payable Balance</span>
            <p class="text-xl font-black font-display mt-0.5 {{ $closingBalance > 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                {{ formatINR($closingBalance) }}
            </p>
        </div>
    </div>

    <!-- Period & Date Filter Bar -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-5 shadow-2xs">
        <form method="GET" action="{{ route('transporters.ledger', $transporter) }}" class="flex flex-col lg:flex-row lg:items-end gap-3 text-xs" x-data="{ selectedPeriod: '{{ $period }}' }">
            <div>
                <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">Period Mode</label>
                <select name="period" x-model="selectedPeriod" class="px-3.5 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-800">
                    <option value="monthly">Monthly</option>
                    <option value="yearly">Yearly</option>
                    <option value="custom">Custom Range</option>
                </select>
            </div>

            <div x-show="selectedPeriod === 'monthly'">
                <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">Month</label>
                <input type="month" name="month" value="{{ $month }}" class="px-3.5 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-800">
            </div>

            <div x-show="selectedPeriod === 'yearly'">
                <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">Year</label>
                <input type="number" name="year" min="2000" max="2100" value="{{ $year }}" class="px-3.5 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-800 w-32">
            </div>

            <div x-show="selectedPeriod === 'custom'" class="flex flex-col sm:flex-row gap-3">
                <div>
                    <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">From Date</label>
                    <input type="date" name="from" value="{{ $fromDate }}" class="px-3.5 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl text-neutral-800">
                </div>
                <div>
                    <label class="block text-[10px] font-bold uppercase text-neutral-400 font-mono mb-1">To Date</label>
                    <input type="date" name="to" value="{{ $toDate }}" class="px-3.5 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl text-neutral-800">
                </div>
            </div>

            <div class="flex items-center gap-2">
                <button type="submit" class="px-5 py-2.5 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black cursor-pointer">
                    Generate Statement
                </button>
                <a href="{{ route('transporters.ledger', ['transporter' => $transporter, 'period' => 'custom']) }}" class="px-3.5 py-2.5 rounded-xl text-xs font-semibold text-neutral-600 bg-[#F5F6F8] hover:bg-neutral-200">
                    All Time
                </a>
            </div>
        </form>
    </div>

    <!-- Card-Based Chronological Ledger Entries (Zero Tables) -->
    <div class="space-y-3">
        <!-- Opening Balance Card -->
        <div class="bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 p-4 sm:px-6 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
            <div>
                <span class="px-2.5 py-0.5 rounded-full bg-white border border-neutral-200 font-mono font-bold text-[10px] text-neutral-700">OPENING BALANCE</span>
                <span class="ml-2 font-bold text-neutral-800">Balance Brought Forward {{ $fromDate ? "before {$fromDate}" : '' }}</span>
            </div>
            <div class="font-mono font-black text-sm text-neutral-900">
                {{ formatINR($openingBalance) }}
            </div>
        </div>

        @forelse($entries as $row)
            @php
                $isFreight = $row['kind'] === 'FREIGHT';
                $isAdj = $row['kind'] === 'ADJUSTMENT';
            @endphp
            <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 sm:px-6 shadow-2xs hover:border-neutral-400 transition-all">
                <div class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-center text-xs">
                    <!-- Date & Entry Kind -->
                    <div class="lg:col-span-2 space-y-1">
                        <span class="font-mono font-bold text-neutral-900 block">{{ \Carbon\Carbon::parse($row['date'])->format('d M Y') }}</span>
                        <span class="inline-block px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase border {{ $isFreight ? 'bg-amber-50 text-amber-800 border-amber-200' : ($isAdj ? 'bg-purple-50 text-purple-800 border-purple-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200') }}">
                            {{ $row['label'] }}
                        </span>
                    </div>

                    <!-- Reference / Shipment / LR -->
                    <div class="lg:col-span-4 space-y-1">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="font-mono font-black text-neutral-900">{{ $row['reference'] }}</span>
                            @if($row['shipment_number'])
                                <span class="px-2 py-0.5 rounded-md bg-[#F5F6F8] border border-neutral-200 font-mono text-[10px] text-neutral-700">
                                    {{ $row['shipment_number'] }}
                                </span>
                            @endif
                            @if(! empty($row['lr_url']))
                                <a href="{{ $row['lr_url'] }}" target="_blank" class="text-[10px] font-bold text-purple-700 hover:underline">View LR →</a>
                            @endif
                        </div>
                        @if(! empty($row['client_names']))
                            <span class="text-[11px] text-neutral-600 block">Client: <b class="text-neutral-800">{{ $row['client_names'] }}</b></span>
                        @endif
                    </div>

                    <!-- Mode & Notes -->
                    <div class="lg:col-span-3 space-y-0.5">
                        <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">{{ $row['mode'] }}</span>
                        <span class="text-neutral-600 block">{{ $row['notes'] ?: '—' }}</span>
                    </div>

                    <!-- Debit / Credit & Running Balance -->
                    <div class="lg:col-span-3 flex lg:flex-col justify-between lg:items-end gap-1 text-right">
                        @if($row['debit'] > 0)
                            <span class="font-mono font-black text-sm text-amber-700">+ {{ formatINR($row['debit']) }} <span class="text-[10px] font-normal">(Payable)</span></span>
                        @else
                            <span class="font-mono font-black text-sm text-emerald-600">- {{ formatINR($row['credit']) }} <span class="text-[10px] font-normal">({{ $isAdj ? 'Adj.' : 'Paid' }})</span></span>
                        @endif
                        <span class="font-mono text-[11px] text-neutral-500">
                            Running Bal: <b class="text-neutral-900">{{ formatINR($row['running_balance']) }}</b>
                        </span>
                    </div>
                </div>
            </div>
        @empty
            <div class="bg-white rounded-2xl border border-dashed border-neutral-200 p-8 text-center text-xs text-neutral-500">
                No freight charges or payments recorded during this period.
            </div>
        @endforelse

        <!-- Closing Balance Card -->
        <div class="bg-[#091315] text-white rounded-2xl p-4 sm:px-6 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
            <div>
                <span class="px-2.5 py-0.5 rounded-full bg-[#D7FF53] text-[#091315] font-mono font-black text-[10px]">CLOSING BALANCE</span>
                <span class="ml-2 font-bold text-neutral-200">Net Payable Balance {{ $toDate ? "as of {$toDate}" : '' }}</span>
            </div>
            <div class="font-mono font-black text-base text-[#D7FF53]">
                {{ formatINR($closingBalance) }}
            </div>
        </div>
    </div>

    <!-- Record Payment / Adjustment Modal -->
    <template x-teleport="body">
        <div x-show="showPaymentModal" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="showPaymentModal = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 max-w-lg w-full max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div>
                        <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Record Transporter Payment / Adjustment</h3>
                        <p class="text-[11px] text-[#D7FF53] font-mono">{{ $transporter->transporter_name }}</p>
                    </div>
                    <button type="button" @click="showPaymentModal = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>

                <form action="{{ route('transporters.payments.store', $transporter) }}" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Entry Type *</label>
                            <select name="entry_type" x-model="entryType" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="PAYMENT">Payment (Bank / Cash / UPI)</option>
                                <option value="ADJUSTMENT">Adjustment / Deduction</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Date *</label>
                            <input type="date" name="payment_date" value="{{ date('Y-m-d') }}" required class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Amount (₹) *</label>
                            <input type="number" step="0.01" min="0.01" name="amount" required placeholder="e.g. 5000" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Payment Mode</label>
                            <select name="payment_mode" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="NEFT">NEFT / RTGS</option>
                                <option value="IMPS">IMPS</option>
                                <option value="UPI">UPI</option>
                                <option value="CHEQUE">Cheque</option>
                                <option value="CASH">Cash</option>
                                <option value="ADJUSTMENT">Adjustment</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Reference / UTR No.</label>
                            <input type="text" name="reference_number" placeholder="UTR / Cheque / Ref #" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Against Shipment (Optional)</label>
                            <select name="commercial_shipment_id" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                                <option value="">-- On Account (General) --</option>
                                @foreach($shipmentsForSelect as $sh)
                                    <option value="{{ $sh->public_id }}">
                                        {{ $sh->lr_number ?: $sh->shipment_number }} ({{ formatINR($sh->freight_amount) }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Notes</label>
                        <textarea name="notes" rows="2" placeholder="Settlement remarks or detention/deduction details..." class="w-full px-3 py-2 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-neutral-100">
                        <button type="button" @click="showPaymentModal = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer">Save Entry</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>
@endsection
