@props([
    'title',
    'subtitle' => null,
    'icon' => null,
    'badge' => null,
    'breadcrumbs' => [],
])

<div {{ $attributes->merge([
    'class' => 'bg-white p-4 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] space-y-3'
]) }}>
    @if (!empty($breadcrumbs))
        <x-breadcrumbs :items="$breadcrumbs" />
    @endif

    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="flex items-center gap-3.5 min-w-0">
            @if ($icon)
                <div class="w-11 h-11 rounded-2xl bg-[#091315] text-[#D7FF53] border border-neutral-800 flex items-center justify-center text-lg shrink-0 shadow-2xs">
                    {!! $icon !!}
                </div>
            @endif
            <div class="space-y-0.5 min-w-0">
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h1 class="text-lg sm:text-xl font-black text-neutral-900 tracking-tight font-display truncate">
                        {{ $title }}
                    </h1>
                    @if ($badge)
                        <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-[#F3FED4] text-[#091315] border border-[#D7FF53] font-mono">
                            {{ $badge }}
                        </span>
                    @endif
                </div>
                @if ($subtitle)
                    <p class="text-xs text-neutral-500 font-medium leading-relaxed">
                        {{ $subtitle }}
                    </p>
                @endif
            </div>
        </div>

        @if (isset($actions) || $slot->isNotEmpty())
            <div class="flex items-center gap-2.5 shrink-0 flex-wrap">
                {{ $actions ?? $slot }}
            </div>
        @endif
    </div>
</div>
