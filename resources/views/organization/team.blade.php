@extends('layouts.app')

@section('title', 'Team Management & Spatie RBAC')

@section('content')
<div class="max-w-5xl mx-auto space-y-6" x-data="{ showInviteModal: false }">
    <!-- Header -->
    <x-page-header
        title="{{ $tenant?->name }} Team & Access"
        subtitle="Manage workspace user accounts, Spatie RBAC roles, and operational permissions"
        icon="👥"
        badge="{{ $members->count() }} Members"
    >
        <x-slot:actions>
            <x-button href="{{ route('organization.settings') }}" wire:navigate variant="secondary" size="sm">
                <span>← Company Settings</span>
            </x-button>
            <x-button type="button" variant="obsidian" size="sm" @click="showInviteModal = true">
                <span>+ Add Team Member</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($errors->any())
        <x-alert type="error" title="Could not add team member">
            <ul class="list-disc list-inside text-[11px] space-y-0.5 mt-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif

    <!-- Card-Based Team Member Directory -->
    <div class="space-y-3">
        <div class="flex items-center justify-between px-1 text-xs">
            <span class="font-bold text-neutral-800 font-display">Active Workspace Directory ({{ $members->count() }})</span>
            <span class="text-[11px] text-neutral-500 font-mono">Isolated to {{ $tenant?->name }}</span>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @foreach($members as $m)
                @php
                    $roleOrder = ['OWNER', 'ADMIN', 'MANAGING_DIRECTOR', 'SALES', 'DISPATCH', 'ACCOUNTS', 'VIEWER'];
                    $spatieRoles = $m->roles?->pluck('name')->map(fn($r) => strtoupper((string) $r))->toArray() ?? [];
                    $effectiveRole = null;
                    if (!empty($spatieRoles)) {
                        foreach ($roleOrder as $candidate) {
                            if (in_array($candidate, $spatieRoles, true)) {
                                $effectiveRole = $candidate;
                                break;
                            }
                        }
                        $effectiveRole = $effectiveRole ?? $spatieRoles[0];
                    } else {
                        $effectiveRole = strtoupper((string) ($m->role ?: 'VIEWER'));
                    }
                @endphp

                <div class="bg-white p-5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] hover:shadow-md transition-all flex flex-col justify-between gap-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-center gap-3.5 min-w-0">
                            <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] font-black text-xs flex items-center justify-center shadow-xs shrink-0 border border-neutral-800 font-display">
                                {{ $m->initials ?? strtoupper(substr($m->name, 0, 2)) }}
                            </div>
                            <div class="min-w-0 space-y-1">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <h3 class="font-extrabold text-sm text-neutral-900 font-display truncate">{{ $m->name }}</h3>
                                    @if($effectiveRole === 'OWNER')
                                        <x-badge variant="amber" size="sm">👑 OWNER</x-badge>
                                    @elseif($effectiveRole === 'ADMIN')
                                        <x-badge variant="obsidian" size="sm">🛡️ ADMIN</x-badge>
                                    @elseif($effectiveRole === 'MANAGING_DIRECTOR')
                                        <x-badge variant="lime-soft" size="sm">⚡ MANAGING_DIRECTOR</x-badge>
                                    @elseif($effectiveRole === 'SALES')
                                        <x-badge variant="emerald" size="sm">💼 SALES</x-badge>
                                    @elseif($effectiveRole === 'DISPATCH')
                                        <x-badge variant="blue" size="sm">🚚 DISPATCH</x-badge>
                                    @elseif($effectiveRole === 'ACCOUNTS')
                                        <x-badge variant="indigo" size="sm">💳 ACCOUNTS</x-badge>
                                    @else
                                        <x-badge variant="neutral" size="sm">👁️ VIEWER</x-badge>
                                    @endif
                                </div>
                                <p class="text-[11px] text-neutral-500 font-mono truncate">{{ $m->email }}</p>
                            </div>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-neutral-100 flex items-center justify-between gap-3 text-xs">
                        <div class="text-[11px] text-neutral-500 font-mono truncate">
                            <span>{{ $m->designation ?: 'Workspace Member' }}</span>
                            @if($m->phone)
                                <span>· {{ $m->phone }}</span>
                            @endif
                        </div>

                        <div class="shrink-0">
                            @if($m->id !== auth()->id() && $effectiveRole !== 'OWNER')
                                <form action="{{ route('organization.team.remove', $m->public_id ?? $m) }}" method="POST"
                                    onsubmit="return confirm('Remove {{ addslashes($m->name) }} from {{ addslashes($tenant?->name ?? 'workspace') }}?');">
                                    @csrf
                                    <button type="submit"
                                        class="px-3.5 py-1.5 text-xs font-bold text-rose-600 hover:text-rose-800 bg-rose-50/60 hover:bg-rose-100 border border-rose-200/80 rounded-full transition-colors cursor-pointer">
                                        Remove
                                    </button>
                                </form>
                            @else
                                <x-badge variant="emerald" size="sm" dot>Active Account</x-badge>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    <!-- Invite Team Member Modal -->
    <x-modal name="showInviteModal" title="Add Team Member" subtitle="Grant workspace access to {{ $tenant?->name }}" icon="👥" maxWidth="lg">
        <form action="{{ route('organization.team.invite') }}" method="POST" class="space-y-4 text-xs"
            x-data="vertixFormSubmit()" @submit="onSubmit($event)">
            @csrf

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <x-input label="First Name" name="first_name" required />
                <x-input label="Last Name" name="last_name" required />
            </div>

            <x-input label="Email Address" type="email" name="email" required />

            <x-input label="Phone Number" name="phone" placeholder="+91..." />

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <x-select label="Role / Permissions" name="role" required>
                    <option value="ADMIN">🛡️ Admin (Full Access)</option>
                    <option value="SALES">💼 Sales (Pipelines & Quotes)</option>
                    <option value="DISPATCH">🚚 Dispatch (LRs & Shipments)</option>
                    <option value="ACCOUNTS">💳 Accounts (Invoices & Receipts)</option>
                    <option value="VIEWER">👁️ Viewer (Read Only)</option>
                </x-select>

                <x-input label="Initial Password" type="password" name="password" required placeholder="Min 6 characters" class="font-mono" />
            </div>

            <div class="flex justify-end gap-2 pt-3 border-t border-neutral-100">
                <x-button type="button" variant="secondary" @click="showInviteModal = false">
                    Cancel
                </x-button>
                <x-button type="submit" variant="primary" x-bind:disabled="isSubmitting">
                    <span x-show="isSubmitting" x-cloak class="vertix-submit-spinner"></span>
                    <span x-text="isSubmitting ? 'Adding...' : 'Add Member'">Add Member</span>
                </x-button>
            </div>
        </form>
    </x-modal>
</div>
@endsection
