@props([
    'eyebrow' => null,
    'title' => null,
    'description' => null,
    'icon' => null,
])

<section {{ $attributes->merge(['class' => 'relative overflow-hidden rounded-3xl bg-slate-900 px-6 py-7 text-white shadow-xl ring-1 ring-white/10 sm:px-8']) }}>
    <div aria-hidden="true" class="pointer-events-none absolute -right-24 -top-24 h-64 w-64 rounded-full bg-primary-500/20 blur-3xl"></div>
    <div aria-hidden="true" class="pointer-events-none absolute -bottom-28 left-1/3 h-64 w-64 rounded-full bg-grcblue-500/25 blur-3xl"></div>

    <div class="relative flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
        <div class="max-w-4xl">
            @if ($eyebrow)
                <p class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-sky-200 ring-1 ring-inset ring-white/15">
                    @if ($icon)
                        <x-filament::icon :icon="$icon" class="h-3.5 w-3.5" aria-hidden="true" />
                    @else
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
                    @endif
                    {{ $eyebrow }}
                </p>
            @endif

            @if ($title)
                <h1 class="mt-4 text-2xl font-semibold tracking-tight sm:text-3xl">{{ $title }}</h1>
            @endif

            @if ($description)
                <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-300 sm:text-base">{{ $description }}</p>
            @endif

            @if ($slot->isNotEmpty())
                <div class="mt-5 flex flex-wrap items-center gap-3">{{ $slot }}</div>
            @endif
        </div>

        @if (isset($aside))
            <div class="shrink-0">{{ $aside }}</div>
        @endif
    </div>
</section>
