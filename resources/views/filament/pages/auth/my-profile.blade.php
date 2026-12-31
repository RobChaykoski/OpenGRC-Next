<x-filament::page>
    @if ($this->requiresTwoFactorEnrolment())
        <div role="alert" class="mb-6">
            <x-filament::section
                :heading="__('auth.two_factor.required_title')"
                icon="heroicon-o-shield-exclamation"
                icon-color="warning"
            >
                <p class="text-sm">{{ __('auth.two_factor.required_body') }}</p>
            </x-filament::section>
        </div>
    @endif

    <div class="divide-y divide-gray-900/10 dark:divide-white/10 [&>*:not(:first-child)]:pt-6 [&>*:not(:last-child)]:pb-6">
        @foreach ($this->getRegisteredMyProfileComponents() as $component)
            @unless(is_null($component))
                @livewire($component)
            @endunless
        @endforeach
    </div>
</x-filament::page>
