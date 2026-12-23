@extends('layouts.app')

@section('title', 'Company Profile & Invoice Settings')

@section('content')
@php
    $logoUrl = null;
    if (!empty($tenant?->logo_url) && \Illuminate\Support\Facades\Route::has('tenants.logo')) {
        $logoUrl = route('tenants.logo', $tenant);
    }
    $reorderThreshold = old('reorder_alert_threshold_pct', $tenant?->settings['reorder_alert_threshold_pct'] ?? 90);
@endphp

<div class="space-y-6 pb-12">
    <!-- Header -->
    <x-page-header
        title="{{ $tenant?->name ?? 'Organization Settings' }}"
        subtitle="{{ $tenant?->tagline ?: 'Organization Profile, Operating Address, GST & Operational Thresholds' }}"
        :badge="$tenant?->plan ?? 'Standard'"
    >
        <x-slot:icon>
            @if($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $tenant?->name ?? 'Company' }}" class="w-full h-full object-contain rounded-xl bg-white p-0.5">
            @else
                <span class="font-black text-base">{{ strtoupper(substr($tenant?->name ?? 'O', 0, 1)) }}</span>
            @endif
        </x-slot:icon>

        <x-slot:actions>
            @if($tenant?->isExportCompany())
                <x-badge variant="lime-soft" dot>Export & Forex Active</x-badge>
            @endif
            <x-button href="{{ route('organization.team') }}" wire:navigate variant="secondary" size="sm">
                <span>👥</span>
                <span>Manage Team ({{ $tenant?->users()->count() ?? 0 }})</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($errors->any())
        <x-alert type="error" title="Please review the highlighted settings">
            <ul class="list-disc list-inside text-[11px] space-y-0.5 mt-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif

    <!-- Settings Form -->
    <form action="{{ route('organization.settings.update') }}" method="POST" enctype="multipart/form-data"
        class="space-y-6" x-data="vertixFormSubmit()" @submit="onSubmit($event)">
        @csrf

        <!-- 1. Organization Identity & Brand Logo -->
        <x-card title="Organization Identity & Brand Logo" subtitle="Legal entity name, industry vertical, primary contact details, and private company logo">
            <div class="space-y-5">
                <!-- Company Logo Upload / Preview -->
                <div class="p-4 rounded-2xl bg-[#F5F6F8] border border-neutral-200/80 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-center gap-3.5">
                        <div class="w-14 h-14 rounded-2xl bg-white border border-neutral-200/80 flex items-center justify-center overflow-hidden shrink-0 shadow-2xs">
                            @if($logoUrl)
                                <img src="{{ $logoUrl }}" alt="{{ $tenant?->name ?? 'Company Logo' }}" class="w-full h-full object-contain p-1">
                            @else
                                <span class="text-lg font-black text-neutral-400 font-display">{{ strtoupper(substr($tenant?->name ?? 'O', 0, 1)) }}</span>
                            @endif
                        </div>
                        <div class="space-y-0.5">
                            <p class="text-xs font-bold text-neutral-900">Company Logo</p>
                            <p class="text-[11px] text-neutral-500">Used on Tax Invoices, Quotations, and Organization Header (PNG, JPG, SVG, WEBP up to 4MB).</p>
                            @if($logoUrl)
                                <label class="inline-flex items-center gap-1.5 text-[11px] font-bold text-rose-600 cursor-pointer pt-1">
                                    <input type="checkbox" name="remove_logo" value="1" class="rounded border-neutral-300 text-rose-600 focus:ring-rose-500">
                                    <span>Remove current logo</span>
                                </label>
                            @endif
                        </div>
                    </div>

                    <div class="shrink-0">
                        <input type="file" name="logo" accept="image/png,image/jpeg,image/jpg,image/svg+xml,image/webp"
                            class="block w-full sm:w-64 text-[11px] text-neutral-600 file:mr-3 file:py-2 file:px-3.5 file:rounded-full file:border-0 file:text-xs file:font-bold file:bg-[#091315] file:text-[#D7FF53] hover:file:bg-black file:cursor-pointer cursor-pointer">
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <x-input label="Company Name" name="name" :value="$tenant?->name" required />
                    <x-input label="Industry Vertical" name="industry" :value="$tenant?->industry" placeholder="e.g. Food Processing & Exports" />
                    <x-input label="Tagline / Sub-title" name="tagline" :value="$tenant?->tagline" placeholder="e.g. Manufacturer & Processor" />
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <x-input label="Primary Email" type="email" name="email" :value="$tenant?->email" />
                    <x-input label="Primary Phone" name="phone" :value="$tenant?->phone" />
                    <x-input label="Official Website" type="url" name="website" :value="$tenant?->website" placeholder="https://..." />
                </div>
            </div>
        </x-card>

        <!-- 2. Company Operating Address & Plant Location -->
        <x-card title="Company Operating Address & Plant Location" subtitle="Printed on official Tax Invoices, Quotations, and LR Consignments">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="md:col-span-2">
                    <x-input label="Operating Street / Survey Address" name="address_line" :value="$tenant?->address_line" placeholder="e.g. Survey No. 128, Highway" />
                </div>
                <x-input label="City" name="city" :value="$tenant?->city" />
                <x-input label="State" name="state" :value="$tenant?->state" />
                <x-input label="Pincode" name="pincode" :value="$tenant?->pincode" />
                <x-input label="Country" name="country" :value="$tenant?->country ?: 'India'" />
            </div>
        </x-card>

        <!-- 3. Tax & Export Trade Compliance -->
        <x-card title="Tax & Export Trade Compliance" subtitle="GSTIN, Import-Export Code (IEC), LUT / ARN, and Food Safety Licenses">
            <div class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <x-input label="Tax ID Label" name="tax_id_label" :value="$tenant?->tax_id_label ?: 'GSTIN'" required />
                    <x-input label="GSTIN Number" name="tax_id_number" :value="$tenant?->tax_id_number" placeholder="e.g. 24AAACR1234F1Z5" class="font-mono uppercase" />
                    <x-input label="PAN Number" name="pan_number" :value="$tenant?->pan_number" placeholder="e.g. AAACR1234F" class="font-mono uppercase" />
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 pt-1">
                    <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1.5">
                        <x-input label="IEC (Import Export Code)" name="iec_code" :value="$tenant?->iec_code" placeholder="e.g. 2408012345 (DGFT)" class="font-mono" />
                        <span class="text-[10px] text-neutral-500 block">Required for International Export Invoicing</span>
                    </div>
                    <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1.5">
                        <x-input label="Export LUT / ARN" name="lut_arn" :value="$tenant?->lut_arn" placeholder="e.g. AD240826001234E" class="font-mono" />
                        <span class="text-[10px] text-neutral-500 block">Letter of Undertaking for Zero-Rated Exports</span>
                    </div>
                    <div class="p-3.5 bg-[#F5F6F8] rounded-2xl border border-neutral-200/80 space-y-1.5">
                        <x-input label="FSSAI License No." name="fssai_number" :value="$tenant?->fssai_number" placeholder="e.g. 10718002000123" class="font-mono" />
                        <span class="text-[10px] text-neutral-500 block">Food Safety Authority License</span>
                    </div>
                </div>
            </div>
        </x-card>

        <!-- 4. Banking & Settlement Details -->
        <x-card title="Banking & Settlement Accounts" subtitle="Printed on Invoices for RTGS / NEFT / Wire Transfer Settlements">
            <div class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <x-input label="Bank Name" name="bank_name" :value="$tenant?->bank_name" placeholder="e.g. HDFC Bank / ICICI Bank" />
                    <x-input label="Account Number" name="bank_account_number" :value="$tenant?->bank_account_number" class="font-mono font-bold" />
                    <x-input label="IFSC Code" name="bank_ifsc_code" :value="$tenant?->bank_ifsc_code" placeholder="e.g. HDFC0000123" class="font-mono uppercase" />
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <x-input label="Swift / BIC Code (Global Wire Transfers)" name="bank_swift_code" :value="$tenant?->bank_swift_code" placeholder="e.g. ICICINBB" class="font-mono uppercase" />
                    <x-input label="Branch Name" name="bank_branch" :value="$tenant?->bank_branch" />
                </div>
            </div>
        </x-card>

        <!-- 5. Currency, Document Prefixes & Reorder Alert Threshold -->
        <x-card title="Currency, Document Prefixes & Reorder Alert Threshold" subtitle="Auto-numbering rules and configurable client reorder opportunity sensitivity">
            <div class="space-y-5">
                <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-6 gap-3">
                    <x-input label="Currency Code" name="currency_code" :value="$tenant?->currency_code ?: 'INR'" required class="font-bold text-center" />
                    <x-input label="Symbol" name="currency_symbol" :value="$tenant?->currency_symbol ?: '₹'" required class="font-bold text-center" />
                    <x-input label="Invoice Prefix" name="invoice_prefix" :value="$tenant?->invoice_prefix ?: 'INV'" required class="font-mono text-center font-bold" />
                    <x-input label="Quote Prefix" name="quotation_prefix" :value="$tenant?->quotation_prefix ?: 'QUO'" required class="font-mono text-center font-bold" />
                    <x-input label="PO Prefix" name="po_prefix" :value="$tenant?->po_prefix ?: 'PO'" required class="font-mono text-center font-bold" />
                    <x-input label="LR Prefix" name="shipment_prefix" :value="$tenant?->shipment_prefix ?: 'SHP'" required class="font-mono text-center font-bold" />
                </div>

                <div class="p-4 rounded-2xl bg-[#F3FED4]/50 border border-[#D7FF53] flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="space-y-1 max-w-2xl">
                        <div class="flex items-center gap-2">
                            <span class="w-2 h-2 rounded-full bg-[#091315]"></span>
                            <label for="reorder_alert_threshold_pct" class="text-xs font-extrabold text-[#091315] font-display">
                                Reorder Alert Threshold (%)
                            </label>
                            <x-badge variant="obsidian" size="sm">Default 90%</x-badge>
                        </div>
                        <p class="text-[11px] text-neutral-700 leading-relaxed">
                            Automatically raises a deduplicated Reorder Opportunity notification for the assigned salesperson when a client's supplied quantity reaches or exceeds this percentage of their confirmed sales order while remaining quantity is still open.
                        </p>
                    </div>
                    <div class="w-full md:w-44 shrink-0">
                        <x-input
                            id="reorder_alert_threshold_pct"
                            name="reorder_alert_threshold_pct"
                            type="number"
                            min="1"
                            max="100"
                            step="1"
                            :value="$reorderThreshold"
                            suffix="%"
                            class="font-mono font-bold text-center"
                        />
                    </div>
                </div>
            </div>
        </x-card>

        <!-- 6. Security Architecture Banner -->
        <div class="bg-[#091315] p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-800 text-white shadow-xl space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-neutral-800 pb-3">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-2xl bg-[#D7FF53]/20 text-[#D7FF53] border border-[#D7FF53]/30 flex items-center justify-center font-bold text-sm shrink-0">
                        🔒
                    </div>
                    <div>
                        <h2 class="text-sm font-extrabold text-white tracking-wide font-display">Enterprise Cryptographic & Multi-Tenant Isolation</h2>
                        <p class="text-[11px] text-[#D7FF53] font-mono">Authenticated Encryption with Associated Data (AEAD) & Fail-Closed Tenant Scoping</p>
                    </div>
                </div>
                <span class="px-3 py-1 rounded-full bg-[#D7FF53]/10 text-[#D7FF53] border border-[#D7FF53]/30 text-[10px] font-mono font-bold w-fit">
                    ● Active
                </span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs">
                <div class="p-4 rounded-2xl bg-white/5 border border-white/10 space-y-1">
                    <span class="font-bold text-[#D7FF53] block font-mono">1. AES-256-GCM Payload Security</span>
                    <p class="text-[11px] text-neutral-400 leading-relaxed">Symmetric authenticated encryption protecting exported operational payloads.</p>
                </div>
                <div class="p-4 rounded-2xl bg-white/5 border border-white/10 space-y-1">
                    <span class="font-bold text-[#D7FF53] block font-mono">2. Opaque Route Tokens</span>
                    <p class="text-[11px] text-neutral-400 leading-relaxed">Cryptographic 32-character public identifiers prevent sequential record enumeration.</p>
                </div>
                <div class="p-4 rounded-2xl bg-white/5 border border-white/10 space-y-1">
                    <span class="font-bold text-[#D7FF53] block font-mono">3. Multi-Tenant Cryptographic Wall</span>
                    <p class="text-[11px] text-neutral-400 leading-relaxed">Strict database and private-disk scoping isolating your company records.</p>
                </div>
            </div>
        </div>

        <!-- Save Button -->
        <div class="flex justify-end gap-3 pt-2">
            <x-button type="submit" variant="primary" size="lg" x-bind:disabled="isSubmitting">
                <span x-show="isSubmitting" x-cloak class="vertix-submit-spinner"></span>
                <span x-text="isSubmitting ? 'Saving Settings...' : 'Save Organization Settings ✓'">Save Organization Settings ✓</span>
            </x-button>
        </div>
    </form>
</div>
@endsection
