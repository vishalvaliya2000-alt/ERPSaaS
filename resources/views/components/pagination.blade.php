@props([
    'paginator' => null,
    'label' => 'records',
])

@if ($paginator && method_exists($paginator, 'hasPages') && ($paginator->hasPages() || $paginator->total() > 0))
    <div {{ $attributes->merge([
        'class' => 'bg-white px-4 sm:px-6 py-3.5 rounded-2xl sm:rounded-3xl border border-neutral-200/80 shadow-[0_2px_12px_rgba(0,0,0,0.02)] flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs'
    ]) }}>
        <div class="text-neutral-500 font-mono text-[11px]">
            Showing
            <span class="font-bold text-neutral-900">{{ $paginator->firstItem() ?? 0 }}</span>
            –
            <span class="font-bold text-neutral-900">{{ $paginator->lastItem() ?? 0 }}</span>
            of
            <span class="font-bold text-neutral-900">{{ $paginator->total() }}</span>
            {{ $label }}
        </div>

        @if ($paginator->hasPages())
            <div class="flex items-center justify-end overflow-x-auto">
                {{ $paginator->withQueryString()->links() }}
            </div>
        @endif
    </div>
@endif
