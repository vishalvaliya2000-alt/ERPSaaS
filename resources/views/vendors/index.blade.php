@extends('layouts.app')

@section('title', 'Vendors & Suppliers Directory')

@section('content')
@php
    $vendorPayloads = [];
    foreach ($vendors as $v) {
        $vendorPayloads[$v->public_id] = [
            'public_id' => $v->public_id,
            'update_url' => route('vendors.update', $v),
            'vendor_code' => $v->vendor_code,
            'company_name' => $v->company_name,
            'contact_person' => $v->contact_person,
            'phone' => $v->phone,
            'email' => $v->email,
            'gstin' => $v->gstin,
            'pan' => $v->pan,
            'city' => $v->city,
            'state' => $v->state,
            'country' => $v->country ?: 'India',
            'address' => $v->address,
            'payment_terms_days' => (int) ($v->payment_terms_days ?? 15),
            'bank_name' => $v->bank_name,
            'bank_account_number' => $v->bank_account_number,
            'bank_ifsc' => $v->bank_ifsc,
            'notes' => $v->notes,
            'is_active' => (bool) $v->is_active,
        ];
    }
@endphp

<div class="space-y-6 pb-12" x-data="vendorsDirectoryApp()">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white p-4 sm:p-6 lg:p-7 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)]">
        <div>
            <div class="flex items-center gap-2 mb-1">
                <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[#F5F6F8] text-neutral-600 border border-neutral-200/80 font-mono uppercase tracking-wider">Procurement</span>
                <span class="text-xs text-neutral-300">·</span>
                <span class="text-xs text-neutral-500 font-medium">{{ $metrics['active'] ?? 0 }} Active Suppliers</span>
            </div>
            <div class="flex items-center gap-3">
                <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] flex items-center justify-center font-black text-base shrink-0 shadow-xs border border-neutral-800 font-display">
                    🌾
                </div>
                <div>
                    <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Vendors & Suppliers</h2>
                    <p class="text-xs text-neutral-500 mt-0.5">
                        Manage raw material traders, packaging suppliers, GSTIN/PAN records, banking details, and credit terms.
                    </p>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2">
            @can('create', \App\Models\Vendor::class)
                <button
                    type="button"
                    @click="showAddModal = true"
                    class="px-5 py-2.5 bg-[#D7FF53] hover:bg-[#c8f043] text-[#091315] font-extrabold text-xs rounded-full shadow-2xs border border-[#c8f043] transition-all flex items-center gap-1.5 cursor-pointer shrink-0 active:scale-95"
                >
                    <span>+ Add Vendor</span>
                </button>
            @endcan
        </div>
    </div>

    <!-- Quick KPIs -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Total Vendors</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ number_format($metrics['total'] ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">Active Suppliers</span>
            <p class="text-xl font-black text-emerald-600 font-display mt-0.5">{{ number_format($metrics['active'] ?? 0) }}</p>
        </div>
        <div class="bg-white rounded-2xl border border-neutral-200/80 p-4 shadow-2xs">
            <span class="text-[10px] font-bold text-neutral-400 uppercase font-mono block">GST Registered</span>
            <p class="text-xl font-black text-neutral-900 font-display mt-0.5">{{ number_format($metrics['gst_registered'] ?? 0) }}</p>
        </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 shadow-2xs">
        <form method="GET" action="{{ route('vendors.index') }}" class="flex flex-col lg:flex-row items-stretch lg:items-center gap-3 text-xs">
            <div class="relative flex-1">
                <span class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-neutral-400">🔍</span>
                <input
                    type="text"
                    name="search"
                    value="{{ $search }}"
                    placeholder="Search vendor name, code, GSTIN, PAN, contact, phone, email, or city..."
                    class="w-full pl-9 pr-8 py-2.5 bg-[#F5F6F8] border border-neutral-200/80 rounded-xl font-medium text-neutral-800 placeholder-neutral-400 focus:bg-white focus:ring-2 focus:ring-[#091315] focus:outline-hidden"
                >
                @if($search !== '')
                    <a href="{{ route('vendors.index', request()->except('search', 'page')) }}" class="absolute inset-y-0 right-0 pr-3 flex items-center text-neutral-400 hover:text-neutral-700">✕</a>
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
                    <a href="{{ route('vendors.index') }}" class="px-3 py-2.5 rounded-xl text-xs font-semibold text-neutral-500 hover:text-neutral-800 hover:bg-neutral-100">Reset</a>
                @endif
            </div>
        </form>
    </div>

    <!-- Responsive Vendor Cards (Zero Tables) -->
    @if($vendors->isEmpty())
        <div class="p-12 text-center bg-white rounded-2xl sm:rounded-3xl border border-dashed border-neutral-200 shadow-2xs space-y-3">
            <div class="w-12 h-12 rounded-2xl bg-neutral-100 text-neutral-400 flex items-center justify-center text-xl mx-auto">🌾</div>
            <h3 class="text-base font-extrabold text-neutral-900 font-display">No Vendors Found</h3>
            <p class="text-xs text-neutral-500 max-w-md mx-auto">
                @if($search !== '' || ($cityFilter && $cityFilter !== 'ALL') || ($stateFilter && $stateFilter !== 'ALL'))
                    No vendors match your current search or filter criteria.
                @else
                    Add your raw material suppliers, box makers, and packaging vendors.
                @endif
            </p>
            @can('create', \App\Models\Vendor::class)
                <button type="button" @click="showAddModal = true" class="px-5 py-2.5 bg-[#D7FF53] hover:bg-[#c8f043] text-[#091315] text-xs font-extrabold rounded-full border border-[#c8f043] cursor-pointer">
                    + Add First Vendor
                </button>
            @endcan
        </div>
    @else
        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
            @foreach($vendors as $v)
                <div class="bg-white rounded-2xl sm:rounded-3xl border border-neutral-200/80 p-4 sm:p-6 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:border-neutral-400 transition-all flex flex-col justify-between space-y-4">
                    <div class="space-y-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-start gap-3 min-w-0">
                                <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] font-black text-sm flex items-center justify-center shrink-0 border border-neutral-800 font-display">
                                    {{ strtoupper(substr($v->company_name, 0, 2)) }}
                                </div>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <h3 class="font-black text-base text-neutral-900 font-display truncate">{{ $v->company_name }}</h3>
                                        @if($v->vendor_code)
                                            <span class="px-2 py-0.5 rounded-full bg-[#F5F6F8] text-neutral-700 border border-neutral-200/80 font-mono font-bold text-[10px]">
                                                {{ $v->vendor_code }}
                                            </span>
                                        @endif
                                    </div>
                                    <p class="text-xs text-neutral-500 mt-0.5">
                                        📍 {{ $v->city ?: '—' }}{{ $v->state ? ', '.$v->state : '' }}{{ $v->country ? ' · '.$v->country : '' }}
                                    </p>
                                </div>
                            </div>

                            <span class="px-2.5 py-1 rounded-full text-[10px] font-bold border shrink-0 {{ $v->is_active ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-neutral-100 text-neutral-500 border-neutral-200' }}">
                                {{ $v->is_active ? 'Active' : 'Inactive' }}
                            </span>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/60 text-xs">
                            <div>
                                <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Contact Person</span>
                                <span class="font-bold text-neutral-900 block">{{ $v->contact_person ?: '—' }}</span>
                                <span class="text-neutral-600 block">{{ $v->phone ?: 'No phone' }}</span>
                                @if($v->email)
                                    <span class="text-[11px] text-neutral-500 block truncate">{{ $v->email }}</span>
                                @endif
                            </div>

                            <div>
                                <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Tax & Terms</span>
                                <span class="font-mono font-bold text-neutral-800 block">GSTIN: {{ $v->gstin ?: 'UNREGISTERED' }}</span>
                                @if($v->pan)
                                    <span class="font-mono text-neutral-600 block">PAN: {{ $v->pan }}</span>
                                @endif
                                <span class="inline-block mt-1 px-2 py-0.5 rounded-full bg-white text-neutral-800 border border-neutral-200/80 font-bold text-[10px]">
                                    {{ $v->payment_terms_days ?? 15 }} Days Terms
                                </span>
                            </div>

                            @if($v->address || $v->bank_name)
                                <div class="sm:col-span-2 pt-2 border-t border-neutral-200/60 grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    @if($v->address)
                                        <div>
                                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Address</span>
                                            <span class="text-neutral-700">{{ $v->address }}</span>
                                        </div>
                                    @endif
                                    @if($v->bank_name || $v->bank_account_number)
                                        <div>
                                            <span class="text-[10px] uppercase font-bold text-neutral-400 font-mono block">Bank Account</span>
                                            <span class="text-neutral-800 font-medium block">{{ $v->bank_name ?: 'Bank' }}</span>
                                            <span class="font-mono text-[11px] text-neutral-600">{{ $v->bank_account_number }}{{ $v->bank_ifsc ? ' · '.$v->bank_ifsc : '' }}</span>
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </div>

                        @if($v->notes)
                            <p class="text-xs text-neutral-600 bg-amber-50/60 border border-amber-200/70 rounded-xl px-3 py-2">
                                📝 {{ $v->notes }}
                            </p>
                        @endif
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex items-center justify-end gap-2">
                        @can('update', $v)
                            <button
                                type="button"
                                @click="openEdit('{{ $v->public_id }}')"
                                class="px-3.5 py-1.5 rounded-full text-xs font-bold text-neutral-800 bg-[#F5F6F8] hover:bg-neutral-200/70 border border-neutral-200/80 transition-colors cursor-pointer"
                            >
                                ✏️ Edit
                            </button>
                        @endcan
                        @can('delete', $v)
                            <form action="{{ route('vendors.destroy', $v) }}" method="POST" class="inline-block" onsubmit="return confirm('Delete vendor {{ $v->company_name }}?');">
                                @csrf
                                <button type="submit" class="px-3.5 py-1.5 rounded-full text-xs font-bold text-rose-600 bg-white hover:bg-rose-50 border border-rose-200 transition-colors cursor-pointer">
                                    🗑️ Delete
                                </button>
                            </form>
                        @endcan
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <x-pagination :paginator="$vendors" label="vendors" />

    <!-- Add Vendor Modal -->
    <template x-teleport="body">
        <div x-show="showAddModal" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="showAddModal = false" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 max-w-2xl w-full max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">🌾</div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Add New Vendor</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono">Raw Material & Packaging Supplier</p>
                        </div>
                    </div>
                    <button type="button" @click="showAddModal = false" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>

                <form action="{{ route('vendors.store') }}" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="block font-bold text-neutral-700 mb-1">Company / Vendor Legal Name *</label>
                            <input type="text" name="company_name" required placeholder="e.g. Agro Commodity Traders" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Vendor Code</label>
                            <input type="text" name="vendor_code" placeholder="Auto-generated" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Contact Person</label>
                            <input type="text" name="contact_person" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Phone / Mobile</label>
                            <input type="text" name="phone" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Email</label>
                            <input type="email" name="email" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">City</label>
                            <input type="text" name="city" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">State</label>
                            <input type="text" name="state" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Payment Terms (Days)</label>
                            <input type="number" min="0" name="payment_terms_days" value="15" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GSTIN</label>
                            <input type="text" name="gstin" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">PAN</label>
                            <input type="text" name="pan" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Country</label>
                            <input type="text" name="country" value="India" class="w-full px-3 py-2 border border-neutral-200 rounded-xl">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Address</label>
                        <textarea name="address" rows="2" class="w-full px-3 py-2 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Bank Name</label>
                            <input type="text" name="bank_name" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Account Number</label>
                            <input type="text" name="bank_account_number" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">IFSC</label>
                            <input type="text" name="bank_ifsc" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono uppercase">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Notes</label>
                        <textarea name="notes" rows="2" class="w-full px-3 py-2 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-neutral-100">
                        <button type="button" @click="showAddModal = false" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer">Save Vendor</button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Edit Vendor Modal -->
    <template x-teleport="body">
        <div x-show="editVendor !== null" x-cloak class="fixed inset-0 z-[100] bg-black/60 backdrop-blur-md flex items-center justify-center p-2 sm:p-4">
            <div @click.outside="editVendor = null" class="bg-white rounded-2xl sm:rounded-3xl shadow-2xl border border-neutral-200/80 max-w-2xl w-full max-h-[92vh] overflow-hidden flex flex-col">
                <div class="p-4 sm:p-5 bg-[#091315] text-white flex items-center justify-between shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 border border-[#D7FF53]/30 text-[#D7FF53] flex items-center justify-center font-bold text-sm">🌾</div>
                        <div>
                            <h3 class="font-extrabold text-sm tracking-tight text-white font-display">Edit Vendor Details</h3>
                            <p class="text-[11px] text-[#D7FF53] font-mono" x-text="editVendor ? editVendor.company_name : ''"></p>
                        </div>
                    </div>
                    <button type="button" @click="editVendor = null" class="text-neutral-400 hover:text-white cursor-pointer p-1">✕</button>
                </div>

                <form :action="editVendor ? editVendor.update_url : '#'" method="POST" class="p-4 sm:p-5 space-y-3 text-xs overflow-y-auto flex-1">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="block font-bold text-neutral-700 mb-1">Company / Vendor Legal Name *</label>
                            <input type="text" name="company_name" x-model="editForm.company_name" required class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Vendor Code</label>
                            <input type="text" name="vendor_code" x-model="editForm.vendor_code" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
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
                            <label class="block font-bold text-neutral-700 mb-1">Payment Terms (Days)</label>
                            <input type="number" min="0" name="payment_terms_days" x-model="editForm.payment_terms_days" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-bold">
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">GSTIN</label>
                            <input type="text" name="gstin" x-model="editForm.gstin" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">PAN</label>
                            <input type="text" name="pan" x-model="editForm.pan" class="w-full px-3 py-2 border border-neutral-200 rounded-xl font-mono uppercase">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Status</label>
                            <select name="is_active" x-model="editForm.is_active" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-bold">
                                <option value="1">Active</option>
                                <option value="0">Inactive</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Address</label>
                        <textarea name="address" rows="2" x-model="editForm.address" class="w-full px-3 py-2 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 p-3 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80">
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Bank Name</label>
                            <input type="text" name="bank_name" x-model="editForm.bank_name" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">Account Number</label>
                            <input type="text" name="bank_account_number" x-model="editForm.bank_account_number" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono">
                        </div>
                        <div>
                            <label class="block font-bold text-neutral-700 mb-1">IFSC</label>
                            <input type="text" name="bank_ifsc" x-model="editForm.bank_ifsc" class="w-full px-3 py-2 border border-neutral-200 bg-white rounded-xl font-mono uppercase">
                        </div>
                    </div>

                    <div>
                        <label class="block font-bold text-neutral-700 mb-1">Notes</label>
                        <textarea name="notes" rows="2" x-model="editForm.notes" class="w-full px-3 py-2 border border-neutral-200 rounded-xl"></textarea>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-neutral-100">
                        <button type="button" @click="editVendor = null" class="px-5 py-2 font-bold text-neutral-600 hover:bg-neutral-100 rounded-full cursor-pointer">Cancel</button>
                        <button type="submit" class="px-5 py-2 font-extrabold text-[#091315] bg-[#D7FF53] hover:bg-[#c8f043] rounded-full shadow-2xs border border-[#c8f043] cursor-pointer">Update Vendor</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
</div>

<script>
    function vendorsDirectoryApp() {
        const payloads = @js($vendorPayloads);
        return {
            showAddModal: false,
            editVendor: null,
            editForm: {},
            openEdit(publicId) {
                const item = payloads[publicId];
                if (!item) return;
                this.editVendor = item;
                this.editForm = Object.assign({}, item, {
                    is_active: item.is_active ? '1' : '0'
                });
            }
        }
    }
</script>
@endsection
