@extends('layouts.app')

@section('title', 'Transporters Directory & Fleet Partners')

@section('content')
@php
    $transporterPayloads = [];
    foreach ($transporters as $t) {
        $transporterPayloads[$t->public_id] = [
            'public_id' => $t->public_id,
            'update_url' => route('transporters.update', $t),
            'transporter_code' => $t->transporter_code,
            'transporter_name' => $t->transporter_name,
            'transporter_id_gst' => $t->transporter_id_gst,
            'pan_number' => $t->pan_number,
            'registration_number' => $t->registration_number,
            'contact_person' => $t->contact_person,
            'phone' => $t->phone,
            'email' => $t->email,
            'city' => $t->city,
            'state' => $t->state,
            'branch_address' => $t->branch_address,
            'operating_areas' => $t->operating_areas,
            'vehicle_types' => $t->vehicle_types,
            'bank_name' => $t->bank_name,
            'account_number' => $t->account_number,
            'ifsc_code' => $t->ifsc_code,
            'opening_balance' => (float) ($t->opening_balance ?? 0),
            'is_active' => (bool) $t->is_active,
        ];
    }

    $hubParts = array_filter([
        $tenant?->address_line,
        $tenant?->city,
        $tenant?->state,
        $tenant?->pincode,
        $tenant?->country,
    ]);
    $hubLocationText = ! empty($hubParts) ? implode(', ', $hubParts) : 'Location not configured yet in Organization Settings';
@endphp

<div class="space-y-6 pb-12" x-data="transportersDirectoryApp()">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-600 border border-neutral-200/80 font-mono uppercase tracking-wider">Transport Directory</span>
                <span class="text-xs text-neutral-300">·</span>
                <span class="text-xs text-neutral-500 font-medium">{{ $metrics['active'] ?? 0 }} Active Providers</span>
            </div>
            <div class="flex items-center gap-3">
                <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center font-black text-base shrink-0 shadow-xs border border-neutral-800 font-display">
                    🚛
                </div>
                <div>
                    <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Transporters</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">
                        Manage transport agencies, operating routes, registration/GSTIN details, shipment history, and freight payable ledgers.
                    </p>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            <a href="{{ route('shipments.index') }}" class="px-4 py-2.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-100 border border-neutral-200/80 shadow-2xs transition-all">
                🚚 Shipments
            </a>
            @can('create', \App\Models\Transporter::class)
                <button
                    type="button"
                    @click="showAddModal = true"
                    class="flex items-center gap-1.5 px-5 py-2.5 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] shadow-2xs transition-all cursor-pointer active:scale-95"
                >
                    <span>+ Add Transporter</span>
                </button>
            @endcan
        </div>
    </div>

    <!-- Operating Hub Context Banner -->
    <div class="bg-[#F3FED4]/60 border border-[#D7FF53] rounded-2xl sm:rounded-3xl p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-neutral-900">
        <div class="flex items-start sm:items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center text-lg shrink-0">📍</div>
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="font-extrabold font-display text-sm">Operating Hub: {{ $tenant?->name ?? 'Active Workspace' }}</span>
                    @if($tenant?->city || $tenant?->state)
                        <span class="px-2.5 py-0.5 rounded-full bg-white border border-neutral-200/80 font-mono text-[10px] font-bold">
                            {{ trim(($tenant->city ?? '').($tenant->city && $tenant->state ? ', ' : '').($tenant->state ?? '')) }}
                        </span>
                    @endif
                </div>
                <p class="text-neutral-700 mt-0.5">{{ $hubLocationText }}</p>
            </div>
        </div>
        @if(! $tenant?->city && ! $tenant?->state && auth()->user()?->isAdmin())
            <a href="{{ route('organization.settings') }}" class="px-3.5 py-1.5 rounded-full bg-white text-[#091315] font-bold border border-neutral-200/80 hover:bg-neutral-50 shrink-0">
                Configure Hub Address →
            </a>
        @endif
    </div>

    <!-- Quick KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Registered Providers</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ number_format($metrics['total'] ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Active Fleet Partners</span>
            <p class="text-xl font-black text-emerald-600 font-display mt-0.5">{{ number_format($metrics['active'] ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Linked Dispatches</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ number_format($metrics['total_shipments'] ?? 0) }}</p>
        </div>
    </div>

    <!-- Search & Filter Toolbar -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 shadow-2xs">
        <form method="GET" action="{{ route('transporters.index') }}" class="flex flex-col lg:flex-row items-stretch lg:items-center gap-3 text-xs">
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-neutral-400">🔍</span>
                <input
                    type="text"
                    name="search"
                    value="{{ $search }}"
                    placeholder="Search provider name, code, GSTIN, PAN, contact, city, operating areas, or vehicles..."
                    class="w-full pl-9 pr-8 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-medium text-neutral-800 placeholder-neutral-400 focus:bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden"
                >
                @if($search !== '')
                    <a href="{{ route('transporters.index', request()->except('search', 'page')) }}" class="absolute inset-y-0 right-0 pr-3 flex items-center text-neutral-400 hover:text-neutral-700">✕</a>
                @endif
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <select name="city" onchange="this.form.submit()" class="px-3 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 cursor-pointer">
                    <option value="ALL">City: All</option>
                    @foreach($cities as $c)
                        <option value="{{ $c }}" {{ $cityFilter === $c ? 'selected' : '' }}>{{ $c }}</option>
                    @endforeach
                </select>

                <select name="state" onchange="this.form.submit()" class="px-3 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 cursor-pointer">
                    <option value="ALL">State: All</option>
                    @foreach($states as $st)
                        <option value="{{ $st }}" {{ $stateFilter === $st ? 'selected' : '' }}>{{ $st }}</option>
                    @endforeach
                </select>

                <select name="status" onchange="this.form.submit()" class="px-3 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-bold text-neutral-700 cursor-pointer">
                    <option value="ALL" {{ $statusFilter === 'ALL' ? 'selected' : '' }}>Status: All</option>
                    <option value="ACTIVE" {{ $statusFilter === 'ACTIVE' ? 'selected' : '' }}>Active Only</option>
                    <option value="INACTIVE" {{ $statusFilter === 'INACTIVE' ? 'selected' : '' }}>Inactive Only</option>
                </select>

                <button type="submit" class="px-4 py-2.5 rounded-xl text-xs font-bold text-white bg-[#091315] hover:bg-black cursor-pointer">Apply</button>

                @if($search !== '' || ($cityFilter !== '' && $cityFilter !== 'ALL') || ($stateFilter !== '' && $stateFilter !== 'ALL') || ($statusFilter !== '' && $statusFilter !== 'ALL'))
                    <a href="{{ route('transporters.index') }}" class="px-3 py-2.5 rounded-xl text-xs font-semibold text-neutral-500 hover:text-neutral-800 hover:bg-neutral-100">Reset</a>
                @endif
            </div>
        </form>
    </div>

    <!-- Responsive Horizontal Provider Cards (Zero Tables) -->
    @if($transporters->isEmpty())
        <div class="p-12 text-center bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 shadow-2xs space-y-3">
            <div class="w-12 h-12 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center text-xl mx-auto">🚛</div>
            <h3 class="text-base font-extrabold text-neutral-900 font-display">No Transport Providers Found</h3>
            <p class="text-xs text-neutral-500 max-w-md mx-auto">
                @if($search !== '' || ($cityFilter && $cityFilter !== 'ALL') || ($stateFilter && $stateFilter !== 'ALL'))
                    No transporters match your current search or filter criteria.
                @else
                    Add your verified road transport carriers manually to link shipments, track freight payables, and manage ledgers.
                @endif
            </p>
            @can('create', \App\Models\Transporter::class)
                <button type="button" @click="showAddModal = true" class="px-5 py-2.5 bg-[#D7FF53] hover:bg-[#c8f043] text-[#091315] text-xs font-extrabold rounded-full border border-[#c8f043] cursor-pointer">
                    + Add First Transporter
                </button>
            @endcan
        </div>
    @else
        <div class="space-y-4">
            @foreach($transporters as $t)
                @php
                    $freightCharged = (float) ($t->total_freight_charged ?? 0);
                    $paymentsTotal = (float) ($t->total_payments_amount ?? 0);
                    $currentBalance = round((float) ($t->opening_balance ?? 0) + $freightCharged - $paymentsTotal, 2);
                @endphp
                <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:border-neutral-400 transition-all space-y-4">
                    <!-- Top Row -->
                    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                        <div class="flex items-start gap-3.5 min-w-0">
                            <div class="w-12 h-12 rounded-2xl bg-[#091315] text-[#D7FF53] font-black text-base flex items-center justify-center shrink-0 border border-neutral-800 font-display">
                                {{ strtoupper(substr($t->transporter_name, 0, 2)) }}
                            </div>
                            <div class="min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <a href="{{ route('transporters.show', $t) }}" class="font-black text-base text-neutral-900 hover:underline font-display">
                                        {{ $t->transporter_name }}
                                    </a>
                                    @if($t->transporter_code)
                                        <span class="px-2 py-0.5 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80 font-mono font-bold text-[10px]">
                                            {{ $t->transporter_code }}
                                        </span>
                                    @endif
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border {{ $t->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-neutral-100 text-neutral-500 border-neutral-200' }}">
                                        {{ $t->is_active ? 'Active' : 'Inactive' }}
                                    </span>
                                </div>
                                <p class="text-xs text-neutral-500 mt-0.5 flex items-center gap-1.5 flex-wrap">
                                    <span>📍 {{ $t->city ?: '—' }}{{ $t->state ? ', '.$t->state : '' }}</span>
                                    @if($t->branch_address)
                                        <span>·</span>
                                        <span class="truncate max-w-md">{{ $t->branch_address }}</span>
                                    @endif
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 flex-wrap shrink-0">
                            <a href="{{ route('transporters.show', $t) }}" class="px-3.5 py-2 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-200/70 border border-neutral-200/80 transition-colors">
                                Profile
                            </a>
                            <a href="{{ route('transporters.ledger', $t) }}" class="px-3.5 py-2 rounded-full text-xs font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] border border-[#c8f043] transition-colors">
                                📒 Ledger
                            </a>
                            @can('update', $t)
                                <button
                                    type="button"
                                    @click="openEdit('{{ $t->public_id }}')"
                                    class="px-3.5 py-2 rounded-full text-xs font-bold text-neutral-700 bg-white hover:bg-neutral-100 border border-neutral-200 transition-colors cursor-pointer"
                                >
                                    Edit
                                </button>
                            @endcan
                            @can('delete', $t)
                                <form action="{{ route('transporters.destroy', $t) }}" method="POST" class="inline-block" onsubmit="return confirm('Delete transporter {{ $t->transporter_name }}?');">
                                    @csrf
                                    <button type="submit" class="px-3 py-2 rounded-full text-xs font-bold text-rose-600 bg-white hover:bg-rose-50 border border-rose-200 transition-colors cursor-pointer">
                                        Delete
                                    </button>
                                </form>
                            @endcan
                        </div>
                    </div>

                    <!-- Horizontal Details Grid -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 text-xs">
                        <div>
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Contact Details</span>
                            <span class="font-bold text-neutral-900 block">{{ $t->contact_person ?: '—' }}</span>
                            <span class="text-neutral-600 block">{{ $t->phone ?: 'No phone' }}</span>
                            @if($t->email)
                                <span class="text-[11px] text-neutral-500 block truncate">{{ $t->email }}</span>
                            @endif
                        </div>

                        <div>
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Registration & Tax</span>
                            <span class="font-mono text-neutral-800 block">GST: {{ $t->transporter_id_gst ?: '—' }}</span>
                            <span class="font-mono text-neutral-600 block">PAN: {{ $t->pan_number ?: '—' }}</span>
                            @if($t->registration_number)
                                <span class="font-mono text-[11px] text-neutral-500 block">Reg: {{ $t->registration_number }}</span>
                            @endif
                        </div>

                        <div>
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Operating Areas</span>
                            <span class="text-neutral-800 font-medium block">{{ $t->operating_areas ?: 'Not specified' }}</span>
                        </div>

                        <div>
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Vehicle Types</span>
                            <span class="text-neutral-800 font-medium block">{{ $t->vehicle_types ?: 'Not specified' }}</span>
                        </div>

                        <div class="sm:text-right">
                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Shipments & Balance</span>
                            <span class="font-black text-neutral-900 block">{{ number_format((int) $t->shipments_count) }} Dispatches</span>
                            <span class="font-mono font-black block mt-0.5 {{ $currentBalance > 0 ? 'text-rose-600' : ($currentBalance < 0 ? 'text-emerald-600' : 'text-neutral-700') }}">
                                Bal: {{ formatINR($currentBalance) }}
                            </span>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <x-pagination :paginator="$transporters" label="transporters" />

    <!-- Add Transporter Modal -->
    <template x-teleport="body">
        <div x-show="showAddModal" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="showAddModal = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 max-w-2xl w-full max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">🚛</div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Add New Transporter</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Register Logistics & Fleet Partner</p>
                        </div>
                    </div>
                    <button type="button" @click="showAddModal = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>

                <form action="{{ route('transporters.store') }}" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="block font-bold text-neutral-700 mb-1">Transporter Name *</label>
                            <input type="text" name="transporter_name" required placeholder="e.g. Patel Roadways Pvt Ltd" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Transporter Code</label>
                            <input type="text" name="transporter_code" placeholder="Auto (TRN-0001)" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Contact Person</label>
                            <input type="text" name="contact_person" placeholder="Primary dispatcher" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone / Mobile</label>
                            <input type="text" name="phone" placeholder="+91 98250 99887" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="email" placeholder="dispatch@carrier.com" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">City</label>
                            <input type="text" name="city" value="{{ $tenant?->city }}" placeholder="City" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">State</label>
                            <input type="text" name="state" value="{{ $tenant?->state }}" placeholder="State" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Opening Balance (₹)</label>
                            <input type="number" step="0.01" name="opening_balance" value="0" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Branch Address</label>
                        <textarea name="branch_address" rows="2" placeholder="Branch / godown address" class="w-full px-3 py-2 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Operating Areas / Routes</label>
                            <input type="text" name="operating_areas" placeholder="e.g. Gujarat, Maharashtra, Delhi NCR" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Vehicle Types</label>
                            <input type="text" name="vehicle_types" placeholder="e.g. 14ft Eicher, 32ft Container, Open Truck" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GSTIN / Transporter ID</label>
                            <input type="text" name="transporter_id_gst" placeholder="24AAAPM1234F1Z5" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">PAN Number</label>
                            <input type="text" name="pan_number" placeholder="AAAPM1234F" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Registration Number</label>
                            <input type="text" name="registration_number" placeholder="Transport reg. no." class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Bank Name</label>
                            <input type="text" name="bank_name" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Account Number</label>
                            <input type="text" name="account_number" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">IFSC Code</label>
                            <input type="text" name="ifsc_code" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono uppercase">
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-neutral-100">
                        <button type="button" @click="showAddModal = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer">Save Transporter</button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Edit Transporter Modal -->
    <template x-teleport="body">
        <div x-show="editTransporter !== null" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="editTransporter = null" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 max-w-2xl w-full max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">🚛</div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Edit Transporter Details</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono" x-text="editTransporter ? editTransporter.transporter_name : ''"></p>
                        </div>
                    </div>
                    <button type="button" @click="editTransporter = null" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>

                <form :action="editTransporter ? editTransporter.update_url : '#'" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="block font-bold text-neutral-700 mb-1">Transporter Name *</label>
                            <input type="text" name="transporter_name" x-model="editForm.transporter_name" required class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Transporter Code</label>
                            <input type="text" name="transporter_code" x-model="editForm.transporter_code" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Contact Person</label>
                            <input type="text" name="contact_person" x-model="editForm.contact_person" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone / Mobile</label>
                            <input type="text" name="phone" x-model="editForm.phone" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="email" x-model="editForm.email" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">City</label>
                            <input type="text" name="city" x-model="editForm.city" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">State</label>
                            <input type="text" name="state" x-model="editForm.state" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Opening Balance (₹)</label>
                            <input type="number" step="0.01" name="opening_balance" x-model="editForm.opening_balance" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Branch Address</label>
                        <textarea name="branch_address" rows="2" x-model="editForm.branch_address" class="w-full px-3 py-2 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Operating Areas / Routes</label>
                            <input type="text" name="operating_areas" x-model="editForm.operating_areas" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Vehicle Types</label>
                            <input type="text" name="vehicle_types" x-model="editForm.vehicle_types" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GSTIN / Transporter ID</label>
                            <input type="text" name="transporter_id_gst" x-model="editForm.transporter_id_gst" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">PAN Number</label>
                            <input type="text" name="pan_number" x-model="editForm.pan_number" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Registration Number</label>
                            <input type="text" name="registration_number" x-model="editForm.registration_number" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Bank Name</label>
                            <input type="text" name="bank_name" x-model="editForm.bank_name" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Account Number</label>
                            <input type="text" name="account_number" x-model="editForm.account_number" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">IFSC Code</label>
                            <input type="text" name="ifsc_code" x-model="editForm.ifsc_code" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono uppercase">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Status</label>
                        <select name="is_active" x-model="editForm.is_active" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                            <option value="1">Active</option>
                            <option value="0">Inactive</option>
                        </select>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-neutral-100">
                        <button type="button" @click="editTransporter = null" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer">Update Transporter</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function transportersDirectoryApp() {
        const payloads = @js($transporterPayloads);
        return {
            showAddModal: false,
            editTransporter: null,
            editForm: {},
            openEdit(publicId) {
                const item = payloads[publicId];
                if (!item) return;
                this.editTransporter = item;
                this.editForm = Object.assign({}, item, {
                    is_active: item.is_active ? '1' : '0'
                });
            }
        }
    }
</script>
@endsection
