@extends('layouts.guest')

@section('title', 'Two-Factor Challenge')

@section('content')
<div class="space-y-6" x-data="{ recovery: false }">

    <!-- Header & Instructions -->
    <div class="text-center space-y-1.5">
        <div class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] text-lg mb-1 shadow-xs border border-neutral-800">
            🔐
        </div>
        <h2 class="text-2xl font-black text-neutral-900 tracking-tight font-display">Two-Factor Authentication</h2>
        <p class="text-xs text-neutral-500 max-w-xs mx-auto" x-show="!recovery">
            Please confirm access to your account by entering the authentication code provided by your authenticator application.
        </p>
        <p class="text-xs text-neutral-500 max-w-xs mx-auto" x-cloak x-show="recovery">
            Please confirm access to your account by entering one of your emergency recovery codes.
        </p>
    </div>

    <!-- Validation Errors -->
    @if ($errors->any())
        <x-alert type="error" title="Verification Error">
            <ul class="list-disc list-inside text-[11px] space-y-0.5 mt-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif

    <form method="POST" action="{{ route('two-factor.login') }}" class="space-y-4 text-xs"
        x-data="vertixFormSubmit()" @submit="onSubmit($event)">
        @csrf

        <!-- 6-digit TOTP Code -->
        <div x-show="!recovery">
            <label for="code" class="block font-bold text-neutral-700 mb-1.5 text-center">
                6-Digit Authentication Code
            </label>
            <input
                type="text"
                id="code"
                name="code"
                x-ref="code"
                inputmode="numeric"
                autofocus
                autocomplete="one-time-code"
                placeholder="000000"
                class="w-full px-3.5 py-3 bg-white border border-neutral-300 rounded-xl text-neutral-900 placeholder-neutral-300 focus:outline-hidden focus:ring-2 focus:ring-[#091315] focus:border-[#091315] text-center font-mono text-xl tracking-[0.4em] font-bold"
            >
        </div>

        <!-- Emergency Recovery Code -->
        <div x-cloak x-show="recovery">
            <label for="recovery_code" class="block font-bold text-neutral-700 mb-1.5 text-center">
                Emergency Recovery Code
            </label>
            <input
                type="text"
                id="recovery_code"
                name="recovery_code"
                x-ref="recovery_code"
                autocomplete="one-time-code"
                placeholder="abcdef1234-..."
                class="w-full px-3.5 py-2.5 bg-white border border-neutral-300 rounded-xl text-neutral-900 placeholder-neutral-400 focus:outline-hidden focus:ring-2 focus:ring-[#091315] focus:border-[#091315] text-center font-mono text-sm"
            >
        </div>

        <!-- Submit Button -->
        <x-button type="submit" variant="obsidian" size="lg" class="w-full shadow-md" x-bind:disabled="isSubmitting">
            <span x-show="isSubmitting" x-cloak class="vertix-submit-spinner"></span>
            <span x-text="isSubmitting ? 'Verifying...' : 'Verify & Continue →'">Verify & Continue →</span>
        </x-button>

        <!-- Toggle Recovery Option -->
        <div class="pt-2 text-center">
            <button
                type="button"
                class="text-xs text-neutral-600 hover:text-[#091315] font-semibold underline cursor-pointer"
                @click="recovery = !recovery; $nextTick(() => { if (recovery) { $refs.recovery_code.focus(); } else { $refs.code.focus(); } })"
            >
                <span x-show="!recovery">Use an emergency recovery code</span>
                <span x-cloak x-show="recovery">Use an authenticator app code</span>
            </button>
        </div>
    </form>

    <!-- Back to Login / Cancel -->
    <div class="pt-4 border-t border-neutral-100 text-center">
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="text-xs text-neutral-400 hover:text-neutral-700 font-medium cursor-pointer">
                Cancel and back to sign in
            </button>
        </form>
    </div>

</div>
@endsection
