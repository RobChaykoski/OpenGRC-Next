@props([
    'title' => null,
    'description' => null,
    'icon' => null,
    'href' => null,
    'linkLabel' => null,
    'accent' => false,
])

<section {{ $attributes->merge(['class' => 'relative flex flex-col overflow-hidden rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10']) }}>
    @if ($accent)
        <div aria-hidden="true" class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-grcblue-500 to-sky-400"></div>
    @endif

    @if ($title || $description || isset($actions) || ($href && $linkLabel))
        <header class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="flex items-center gap-3">
                    @if ($icon)
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-primary-600 dark:bg-white/5 dark:text-primary-400">
                            <x-filament::icon :icon="$icon" class="h-4 w-4" aria-hidden="true" />
                        </span>
                    @endif
                    @if ($title)
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ $title }}</h2>
                    @endif
                </div>
                @if ($description)
                    <p class="mt-1.5 max-w-3xl text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $description }}</p>
                @endif
            </div>

            <div class="flex shrink-0 items-center gap-3">
                @if ($href && $linkLabel)
                    <a href="{{ $href }}" class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">{{ $linkLabel }} &rarr;</a>
                @endif
                @isset($actions)
                    {{ $actions }}
                @endisset
            </div>
        </header>
    @endif

    <div class="mt-4 flex-1 first:mt-0">{{ $slot }}</div>
</section>
