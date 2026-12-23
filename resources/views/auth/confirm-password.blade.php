@extends('layouts.guest')

@section('title', 'Confirm Password')

@section('content')
<div class="space-y-6">

    <!-- Header & Instructions -->
    <div class="text-center space-y-1.5">
        <div class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] text-lg mb-1 shadow-xs border border-neutral-800">
            🔒
        </div>
        <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Confirm Password</h2>
        <p class="text-xs text-neutral-500 max-w-xs mx-auto">
            This is a secure area of the application. Please confirm your password before continuing.
        </p>
    </div>

    <!-- Validation Errors -->
    @if ($errors->any())
        <x-alert type="error" title="Confirmation Error">
            <ul class="list-disc list-inside text-[11px] space-y-0.5 mt-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif

    <form method="POST" action="{{ route('password.confirm') }}" class="space-y-4 text-xs"
        x-data="vertixFormSubmit()" @submit="onSubmit($event)">
        @csrf

        <x-input
            label="Current Password"
            type="password"
            id="password"
            name="password"
            required
            autofocus
            autocomplete="current-password"
            placeholder="••••••••"
        />

        <x-button type="submit" variant="obsidian" size="lg" class="w-full shadow-md" x-bind:disabled="isSubmitting">
            <span x-show="isSubmitting" x-cloak class="vertix-submit-spinner"></span>
            <span x-text="isSubmitting ? 'Confirming...' : 'Confirm & Continue →'">Confirm & Continue →</span>
        </x-button>
    </form>

</div>
@endsection
