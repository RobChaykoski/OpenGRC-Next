<x-filament-panels::page>
    <div class="grid gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.my_work')"
            :title="__('Policy acknowledgement')"
            :description="__('pages.my_work.policies_description')"
            icon="heroicon-o-check-badge"
        />

        @php($items = $this->policies())

        @if ($items === [])
            <x-grc.empty-state
                icon="heroicon-o-document-text"
                :title="__('pages.my_work.empty_policies')"
                :description="__('pages.my_work.empty_policies_description')"
                :action-label="__('pages.my_work.open_policies')"
                :action-url="\App\Filament\Resources\PolicyResource::getUrl()"
            />
        @else
            <div class="grid gap-4">
                @foreach ($items as $item)
                    @php($policy = $item['policy'])
                    <x-grc.card
                        wire:key="policy-{{ $policy->id }}"
                        :title="$policy->name"
                        :description="trim($policy->code.($policy->effective_date ? ' · effective '.$policy->effective_date->toFormattedDateString() : ''))"
                        :href="$this->policyUrl($policy)"
                        linkLabel="Read the policy"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            @if ($item['current'])
                                <span class="inline-flex rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-medium text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200">
                                    Acknowledged
                                </span>
                            @elseif ($item['acknowledged_at'])
                                <span class="inline-flex rounded-full bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-800 dark:bg-amber-500/20 dark:text-amber-200">
                                    Policy updated — acknowledge again
                                </span>
                            @else
                                <span class="inline-flex rounded-full bg-rose-100 px-2.5 py-1 text-xs font-medium text-rose-800 dark:bg-rose-500/20 dark:text-rose-200">
                                    Not acknowledged
                                </span>
                            @endif

                            <x-filament::button
                                size="sm"
                                wire:click="acknowledge({{ $policy->id }})"
                                :color="$item['current'] ? 'gray' : 'primary'"
                            >
                                {{ $item['current'] ? 'Acknowledge again' : 'Acknowledge' }}
                            </x-filament::button>
                        </div>

                        @if ($item['acknowledged_at'])
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                                Last acknowledged {{ $item['acknowledged_at']->diffForHumans() }}.
                            </p>
                        @endif
                    </x-grc.card>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-panels::page>
