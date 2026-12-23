@props([
    'type' => 'card',
    'count' => 1,
])

<div {{ $attributes->merge(['class' => 'space-y-3']) }} role="status" aria-label="Loading content">
    @if ($type === 'card')
        @for ($i = 0; $i < $count; $i++)
            <div class="bg-white p-5 sm:p-6 rounded-2xl sm:rounded-3xl border border-neutral-200/80 space-y-4">
                <div class="flex items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-2xl skeleton-shimmer shrink-0"></div>
                        <div class="space-y-1.5">
                            <div class="h-3 w-20 rounded-full skeleton-shimmer"></div>
                            <div class="h-4 w-36 rounded-full skeleton-shimmer"></div>
                        </div>
                    </div>
                    <div class="h-6 w-16 rounded-full skeleton-shimmer"></div>
                </div>
                <div class="h-8 w-40 rounded-xl skeleton-shimmer"></div>
                <div class="h-2 w-full rounded-full skeleton-shimmer"></div>
            </div>
        @endfor
    @elseif ($type === 'stat')
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            @for ($i = 0; $i < $count; $i++)
                <div class="bg-white p-5 rounded-3xl border border-neutral-200/80 space-y-3">
                    <div class="flex items-center justify-between">
                        <div class="h-3 w-24 rounded-full skeleton-shimmer"></div>
                        <div class="w-8 h-8 rounded-xl skeleton-shimmer"></div>
                    </div>
                    <div class="h-7 w-32 rounded-xl skeleton-shimmer"></div>
                    <div class="h-3 w-20 rounded-full skeleton-shimmer"></div>
                </div>
            @endfor
        </div>
    @elseif ($type === 'list')
        <div class="space-y-2.5">
            @for ($i = 0; $i < $count; $i++)
                <div class="bg-white p-4 rounded-2xl border border-neutral-200/80 flex items-center justify-between gap-4">
                    <div class="flex items-center gap-3 flex-1">
                        <div class="w-9 h-9 rounded-xl skeleton-shimmer shrink-0"></div>
                        <div class="space-y-1.5 flex-1">
                            <div class="h-3.5 w-44 rounded-full skeleton-shimmer"></div>
                            <div class="h-3 w-28 rounded-full skeleton-shimmer"></div>
                        </div>
                    </div>
                    <div class="h-7 w-20 rounded-full skeleton-shimmer shrink-0"></div>
                </div>
            @endfor
        </div>
    @elseif ($type === 'table')
        <div class="bg-white rounded-3xl border border-neutral-200/80 p-6 space-y-4">
            <div class="flex items-center justify-between pb-4 border-b border-neutral-100">
                <div class="h-8 w-64 rounded-full skeleton-shimmer"></div>
                <div class="h-8 w-32 rounded-full skeleton-shimmer"></div>
            </div>
            @for ($i = 0; $i < $count; $i++)
                <div class="flex items-center justify-between py-3 border-b border-neutral-100 last:border-0 gap-3">
                    <div class="h-4 w-40 rounded-full skeleton-shimmer"></div>
                    <div class="h-4 w-28 rounded-full skeleton-shimmer"></div>
                    <div class="h-4 w-20 rounded-full skeleton-shimmer"></div>
                    <div class="h-6 w-16 rounded-full skeleton-shimmer"></div>
                </div>
            @endfor
        </div>
    @elseif ($type === 'line')
        @for ($i = 0; $i < $count; $i++)
            <div class="h-4 rounded-full w-full skeleton-shimmer"></div>
        @endfor
    @endif
</div>
