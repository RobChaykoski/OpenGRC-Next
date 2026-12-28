@props([
    'label',
    'value',
    'detail' => null,
    'tone' => 'neutral',
    'icon' => null,
])

@php
    $toneClass = match ($tone) {
        'success' => 'text-emerald-600 dark:text-emerald-400',
        'warning' => 'text-amber-600 dark:text-amber-400',
        'danger' => 'text-rose-600 dark:text-rose-400',
        'accent' => 'text-grcblue-400',
        default => 'text-gray-950 dark:text-white',
    };
@endphp

<article {{ $attributes->merge(['class' => 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10']) }}>
    <div class="flex items-start justify-between gap-3">
        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $label }}</p>
        @if ($icon)
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-500 dark:bg-white/5 dark:text-gray-300">
                <x-filament::icon :icon="$icon" class="h-4 w-4" aria-hidden="true" />
            </span>
        @endif
    </div>
    <p class="mt-3 text-2xl font-semibold tabular-nums {{ $toneClass }}">{{ $value }}</p>
    @if ($detail)
        <p class="mt-1 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ $detail }}</p>
    @endif
</article>
