@extends('layouts.app')

@section('title', 'Excel Reports & Export')

@section('content')
<div class="space-y-6">
    <!-- Header -->
    <x-page-header
        title="Excel Reports & Export"
        subtitle="Generate and download multi-sheet Excel workbooks directly from your tenant-isolated ERP database."
        icon="📊"
        badge=".xlsx Export"
    >
        <x-slot:actions>
            <x-button href="{{ route('excel.export') }}" variant="primary" size="md">
                <span>📊</span>
                <span>Download Multi-Sheet Excel (.xlsx)</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <x-alert type="lime" title="Single Source of Truth" :dismissible="false">
        All spreadsheets are generated in real time from verified tenant records, sales orders, consignments, invoices, and bank receipts.
    </x-alert>

    <!-- Records Breakdown -->
    <x-card title="Current Database Records" subtitle="Overview of live workspace records included in the multi-sheet export.">
        <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-3 sm:gap-4">
            <div class="p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1">
                <span class="text-[10px] font-bold uppercase text-neutral-400 block font-mono">Clients</span>
                <p class="text-2xl font-black text-neutral-900 font-display">{{ $stats['customers_count'] }}</p>
            </div>

            <div class="p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1">
                <span class="text-[10px] font-bold uppercase text-neutral-400 block font-mono">Products</span>
                <p class="text-2xl font-black text-neutral-900 font-display">{{ $stats['products_count'] }}</p>
            </div>

            <div class="p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1">
                <span class="text-[10px] font-bold uppercase text-neutral-400 block font-mono">Sales Orders</span>
                <p class="text-2xl font-black text-neutral-900 font-display">{{ $stats['orders_count'] }}</p>
            </div>

            <div class="p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1">
                <span class="text-[10px] font-bold uppercase text-neutral-400 block font-mono">Shipments (LRs)</span>
                <p class="text-2xl font-black text-neutral-900 font-display">{{ $stats['shipments_count'] }}</p>
            </div>

            <div class="p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1">
                <span class="text-[10px] font-bold uppercase text-neutral-400 block font-mono">Invoices</span>
                <p class="text-2xl font-black text-neutral-900 font-display">{{ $stats['invoices_count'] }}</p>
            </div>

            <div class="p-4 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1">
                <span class="text-[10px] font-bold uppercase text-neutral-400 block font-mono">Payment Receipts</span>
                <p class="text-2xl font-black text-neutral-900 font-display">{{ $stats['receipts_count'] }}</p>
            </div>
        </div>
    </x-card>
</div>
@endsection
