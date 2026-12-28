<x-filament-panels::page>
    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.access')"
            :title="__('access_governance.title')"
            :description="__('access_governance.intro.body')"
            icon="heroicon-o-lock-closed"
        >
            <a href="{{ route('filament.app.resources.protected-resources.index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('access_governance.links.resources') }}
            </a>
            <a href="{{ route('filament.app.resources.access-policies.index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                {{ __('access_governance.links.policies') }}
            </a>
            <a href="{{ route('filament.app.resources.access-grants.index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                {{ __('access_governance.links.grants') }}
            </a>
            <a href="{{ route('filament.app.resources.access-decisions.index') }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                {{ __('access_governance.links.decisions') }}
            </a>
        </x-grc.page-hero>

        <div class="grid gap-4 lg:grid-cols-3">
            <x-grc.card
                :title="__('access_governance.intro.data_title')"
                :description="__('access_governance.intro.data_body')"
                icon="heroicon-o-circle-stack"
                accent
            />
            <x-grc.card
                :title="__('access_governance.intro.rules_title')"
                :description="__('access_governance.intro.rules_body')"
                icon="heroicon-o-scale"
                accent
            />
            <x-grc.card
                :title="__('access_governance.intro.runtime_title')"
                :description="__('access_governance.intro.runtime_body')"
                icon="heroicon-o-bolt"
                accent
            />
        </div>

        <div class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50/70 p-4 text-sm text-amber-900 dark:border-amber-400/20 dark:bg-amber-400/5 dark:text-amber-200">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700 dark:bg-amber-400/10 dark:text-amber-300">
                <x-filament::icon icon="heroicon-o-shield-exclamation" class="h-4 w-4" aria-hidden="true" />
            </span>
            <div>
                <p class="font-semibold">{{ __('access_governance.intro.callout_title') }}</p>
                <p class="mt-1 leading-6">{{ __('access_governance.intro.no_decision') }}</p>
            </div>
        </div>

        @livewire(\App\Filament\Widgets\AccessPostureWidget::class)

        @livewire(\App\Filament\Widgets\AccessExposureWidget::class)
    </div>
</x-filament-panels::page>
