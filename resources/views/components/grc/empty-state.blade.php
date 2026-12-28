@props([
    'icon' => 'heroicon-o-inbox',
    'title',
    'description' => null,
    'actionLabel' => null,
    'actionUrl' => null,
])

<div {{ $attributes->merge(['class' => 'flex flex-col items-center justify-center rounded-2xl border border-dashed border-gray-300 bg-gray-50/70 px-6 py-10 text-center dark:border-white/10 dark:bg-white/[0.03]']) }}>
    <span class="flex h-11 w-11 items-center justify-center rounded-full bg-white text-gray-400 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/10">
        <x-filament::icon :icon="$icon" class="h-5 w-5" aria-hidden="true" />
    </span>
    <p class="mt-3 text-sm font-semibold text-gray-950 dark:text-white">{{ $title }}</p>
    @if ($description)
        <p class="mt-1 max-w-xl text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $description }}</p>
    @endif
    @if ($actionLabel && $actionUrl)
        <a href="{{ $actionUrl }}" class="mt-4 inline-flex items-center gap-2 rounded-lg bg-primary-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-500">
            {{ $actionLabel }}
        </a>
    @endif
</div>
