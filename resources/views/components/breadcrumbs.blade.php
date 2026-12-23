@props([
    'items' => [],
])

<nav class="flex items-center flex-wrap gap-1.5 text-xs text-neutral-500 font-medium" aria-label="Breadcrumb">
    <a href="{{ route('dashboard') }}" wire:navigate class="hover:text-neutral-900 transition-colors flex items-center gap-1">
        <span class="w-2 h-2 rounded-full bg-[#D7FF53]"></span>
        <span>Dashboard</span>
    </a>

    @foreach ($items as $item)
        <span class="text-neutral-300 select-none">/</span>
        @if (isset($item['url']) && $item['url'])
            <a href="{{ $item['url'] }}" wire:navigate class="hover:text-neutral-900 transition-colors truncate max-w-[160px] sm:max-w-xs">
                {{ $item['label'] }}
            </a>
        @else
            <span class="text-neutral-900 font-bold truncate max-w-[200px] sm:max-w-xs font-display">
                {{ $item['label'] }}
            </span>
        @endif
    @endforeach
</nav>
