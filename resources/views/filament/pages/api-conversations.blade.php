<x-filament-panels::page>
    @php
        $filters = $overview['filters'];
        $query = array_filter($filters, fn ($value) => $value !== null);
        $baseUrl = \App\Filament\Pages\ApiConversations::getUrl();
    @endphp

    <div class="flex flex-col gap-6">
        <x-grc.page-hero
            :eyebrow="__('navigation.groups.governance')"
            :title="__('pages.api_conversations.title')"
            :description="__('pages.api_conversations.description')"
            icon="heroicon-o-arrows-right-left"
        >
            <a href="{{ $baseUrl }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-900 shadow-sm hover:bg-slate-100">
                {{ __('pages.api_conversations.refresh') }}
            </a>
            <a href="{{ $estate_url }}" class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-semibold text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">
                {{ __('pages.api_conversations.open_estate') }}
            </a>
        </x-grc.page-hero>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-grc.stat-card
                :label="__('pages.api_conversations.calls')"
                :value="number_format($overview['total'])"
                :detail="__('pages.api_conversations.window', ['hours' => $overview['window_hours']])"
                icon="heroicon-o-arrows-right-left"
            />
            <x-grc.stat-card
                :label="__('pages.api_conversations.success_rate')"
                :value="$overview['success_rate'] === null ? '—' : $overview['success_rate'].'%'"
                :detail="__('pages.api_conversations.successful', ['count' => number_format($overview['successful'])])"
                :tone="$overview['success_rate'] === null ? 'neutral' : ($overview['failed'] === 0 ? 'success' : ($overview['success_rate'] >= 95 ? 'warning' : 'danger'))"
                icon="heroicon-o-check-circle"
            />
            <x-grc.stat-card
                :label="__('pages.api_conversations.failed')"
                :value="number_format($overview['failed'])"
                :detail="__('pages.api_conversations.failed_detail')"
                :tone="$overview['failed'] > 0 ? 'danger' : 'success'"
                icon="heroicon-o-exclamation-triangle"
            />
            <x-grc.stat-card
                :label="__('pages.api_conversations.latency')"
                :value="$overview['avg_latency'] === null ? '—' : number_format($overview['avg_latency']).' ms'"
                :detail="__('pages.api_conversations.latency_detail')"
                icon="heroicon-o-clock"
            />
        </div>

        <x-grc.card
            :title="__('pages.api_conversations.connections')"
            :description="__('pages.api_conversations.connections_description')"
        >
            @if ($overview['connections'] === [])
                <x-grc.empty-state
                    icon="heroicon-o-arrows-right-left"
                    :title="__('pages.api_conversations.empty_title')"
                    :description="__('pages.api_conversations.empty_description')"
                />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-3">{{ __('pages.api_conversations.source') }}</th>
                                <th class="py-2 pr-3">{{ __('pages.api_conversations.target') }}</th>
                                <th class="py-2 pr-3">{{ __('pages.api_conversations.direction') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('pages.api_conversations.calls') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('pages.api_conversations.failed') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('pages.api_conversations.latency') }}</th>
                                <th class="py-2 pr-3">{{ __('pages.api_conversations.status') }}</th>
                                <th class="py-2">{{ __('pages.api_conversations.last_seen') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($overview['connections'] as $connection)
                                <tr>
                                    <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $connection['source_app'] }}</td>
                                    <td class="py-2.5 pr-3 text-gray-700 dark:text-gray-200">{{ $connection['target_app'] ?? '—' }}</td>
                                    <td class="py-2.5 pr-3 text-xs text-gray-500 dark:text-gray-400">{{ __('pages.api_conversations.directions.'.$connection['direction']) }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ number_format($connection['calls']) }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums {{ $connection['failures'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-500 dark:text-gray-400' }}">{{ number_format($connection['failures']) }}</td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $connection['avg_latency'] === null ? '—' : number_format($connection['avg_latency']).' ms' }}</td>
                                    <td class="py-2.5 pr-3">
                                        <x-filament::badge :color="match ($connection['status']) { 'healthy' => 'success', 'warning' => 'warning', default => 'danger' }">
                                            {{ __('pages.api_conversations.statuses.'.$connection['status']) }}
                                        </x-filament::badge>
                                    </td>
                                    <td class="py-2.5 text-gray-500 dark:text-gray-400">{{ $connection['last_seen']?->diffForHumans() ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-grc.card>

        <x-grc.card
            :title="__('pages.api_conversations.recent')"
            :description="__('pages.api_conversations.recent_description')"
        >
            <div class="mb-4 flex flex-wrap items-center gap-2" aria-label="{{ __('pages.api_conversations.filter_label') }}">
                <a href="{{ $baseUrl }}" @class([
                    'rounded-lg px-3 py-1.5 text-xs font-semibold ring-1 ring-inset',
                    'bg-gray-900 text-white ring-gray-900 dark:bg-white dark:text-gray-900 dark:ring-white' => $filters['direction'] === null,
                    'bg-white text-gray-700 ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10' => $filters['direction'] !== null,
                ])>{{ __('pages.api_conversations.all_directions') }}</a>
                @foreach (['outbound', 'inbound'] as $direction)
                    <a href="{{ $baseUrl.'?direction='.$direction }}" @class([
                        'rounded-lg px-3 py-1.5 text-xs font-semibold ring-1 ring-inset',
                        'bg-gray-900 text-white ring-gray-900 dark:bg-white dark:text-gray-900 dark:ring-white' => $filters['direction'] === $direction,
                        'bg-white text-gray-700 ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10' => $filters['direction'] !== $direction,
                    ])>{{ __('pages.api_conversations.directions.'.$direction) }}</a>
                @endforeach
            </div>

            @if ($overview['recent'] === [])
                <x-grc.empty-state
                    icon="heroicon-o-signal"
                    :title="__('pages.api_conversations.empty_recent_title')"
                    :description="__('pages.api_conversations.empty_recent_description')"
                />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pr-3">{{ __('pages.api_conversations.when') }}</th>
                                <th class="py-2 pr-3">{{ __('pages.api_conversations.conversation') }}</th>
                                <th class="py-2 pr-3">{{ __('pages.api_conversations.request') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('pages.api_conversations.status_code') }}</th>
                                <th class="py-2 pr-3 text-right">{{ __('pages.api_conversations.latency') }}</th>
                                <th class="py-2">{{ __('pages.api_conversations.result') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($overview['recent'] as $event)
                                <tr>
                                    <td class="py-2.5 pr-3 whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">{{ $event['occurred_at']?->format('H:i:s') }}</td>
                                    <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">
                                        {{ $event['source_app'] }} <span aria-hidden="true" class="text-gray-400">→</span> {{ $event['target_app'] ?? '—' }}
                                    </td>
                                    <td class="py-2.5 pr-3 font-mono text-xs text-gray-600 dark:text-gray-300">
                                        <span class="font-semibold">{{ $event['method'] }}</span> {{ $event['path'] }}
                                    </td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums {{ $event['success'] ? 'text-gray-600 dark:text-gray-300' : 'text-rose-600 dark:text-rose-400' }}">
                                        {{ $event['status_code'] ?? '—' }}
                                    </td>
                                    <td class="py-2.5 pr-3 text-right tabular-nums text-gray-600 dark:text-gray-300">{{ $event['latency_ms'] === null ? '—' : number_format($event['latency_ms']).' ms' }}</td>
                                    <td class="py-2.5 text-xs">
                                        @if ($event['success'])
                                            <span class="text-emerald-600 dark:text-emerald-400">{{ __('pages.api_conversations.ok') }}</span>
                                        @else
                                            <span class="text-rose-600 dark:text-rose-400">{{ $event['error_class'] ?? __('pages.api_conversations.failed') }}</span>
                                            @if ($event['error_message'])
                                                <span class="block max-w-md truncate text-gray-500 dark:text-gray-400" title="{{ $event['error_message'] }}">{{ $event['error_message'] }}</span>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <p class="mt-4 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ __('pages.api_conversations.metadata_note') }}</p>
        </x-grc.card>
    </div>
</x-filament-panels::page>
