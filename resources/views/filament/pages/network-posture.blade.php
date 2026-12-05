<x-filament-panels::page>
    @php
        $summary = $this->report['summary'] ?? [];
        $devices = $this->report['devices'] ?? [];
        $failures = $this->report['failures'] ?? [];

        $cards = [
            [
                'label' => __('network_posture.summary.devices'),
                'value' => $summary['devices'] ?? 0,
                'detail' => __('network_posture.table.description'),
                'tone' => 'gray',
            ],
            [
                'label' => __('network_posture.summary.fresh'),
                'value' => $summary['fresh'] ?? 0,
                'detail' => __('network_posture.summary.latest').': '.
                    (($summary['latestCapturedAt'] ?? null)?->diffForHumans() ?? __('network_posture.badges.unknown')),
                'tone' => ($summary['stale'] ?? 0) === 0 ? 'success' : 'warning',
            ],
            [
                'label' => __('network_posture.summary.stale'),
                'value' => $summary['stale'] ?? 0,
                'detail' => __('network_posture.summary.unreachable').': '.($summary['unreachable'] ?? 0),
                'tone' => ($summary['stale'] ?? 0) > 0 ? 'warning' : 'success',
            ],
            [
                'label' => __('network_posture.summary.unreadable'),
                'value' => $summary['unreadableCollectors'] ?? 0,
                'detail' => collect($summary['unreadableByName'] ?? [])
                    ->map(fn (int $count, string $name): string => $name.' ('.$count.')')
                    ->implode(', ') ?: __('network_posture.collectors.none'),
                'tone' => ($summary['unreadableCollectors'] ?? 0) > 0 ? 'warning' : 'success',
            ],
            [
                'label' => __('network_posture.summary.failing_checks'),
                'value' => $summary['failingChecks'] ?? 0,
                'detail' => __('network_posture.failures.description'),
                'tone' => ($summary['failingChecks'] ?? 0) > 0 ? 'danger' : 'success',
            ],
            [
                'label' => __('network_posture.summary.failing_devices'),
                'value' => $summary['failingDevices'] ?? 0,
                'detail' => __('network_posture.table.device'),
                'tone' => ($summary['failingDevices'] ?? 0) > 0 ? 'danger' : 'success',
            ],
            [
                'label' => __('network_posture.summary.drifting'),
                'value' => $summary['drifting'] ?? 0,
                'detail' => __('network_posture.summary.unbaselined', ['count' => $summary['unbaselined'] ?? 0]),
                'tone' => ($summary['drifting'] ?? 0) > 0 ? 'danger' : 'success',
            ],
        ];

        $toneClass = fn (string $tone): string => match ($tone) {
            'success' => 'text-emerald-600 dark:text-emerald-400',
            'warning' => 'text-amber-600 dark:text-amber-400',
            'danger' => 'text-red-600 dark:text-red-400',
            default => 'text-gray-900 dark:text-white',
        };
    @endphp

    <div class="grid gap-6">
        <x-filament::section>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                {{ __('network_posture.intro.title') }}
            </h2>
            <p class="mt-2 max-w-4xl text-sm leading-6 text-gray-600 dark:text-gray-300">
                {{ __('network_posture.intro.body') }}
            </p>
        </x-filament::section>

        @if ($devices === [])
            <x-filament::section>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ __('network_posture.empty.heading') }}
                </h2>
                <p class="mt-2 max-w-4xl text-sm leading-6 text-gray-600 dark:text-gray-300">
                    {{ __('network_posture.empty.body') }}
                </p>

                @if ($this->canOperate())
                    <div class="mt-4 grid gap-3">
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                {{ __('network_posture.commands.collect') }}
                            </p>
                            <pre class="mt-1 overflow-x-auto rounded-lg bg-gray-950 p-4 text-xs leading-6 text-gray-100">python3 tools/network-posture-client/opengrc_network_posture.py --config /conf/config.xml --supported-series &lt;series&gt; --latest-version &lt;version&gt; --out network-posture.json</pre>
                        </div>
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                {{ __('network_posture.commands.ingest') }}
                            </p>
                            <pre class="mt-1 overflow-x-auto rounded-lg bg-gray-950 p-4 text-xs leading-6 text-gray-100">php artisan opengrc:network:ingest network-posture.json</pre>
                        </div>
                    </div>
                @endif
            </x-filament::section>
        @else
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($cards as $card)
                    <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-white/5">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            {{ $card['label'] }}
                        </p>
                        <p class="mt-2 text-2xl font-semibold {{ $toneClass($card['tone']) }}">
                            {{ $card['value'] }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ $card['detail'] }}
                        </p>
                    </div>
                @endforeach
            </div>

            <x-filament::section>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ __('network_posture.table.heading') }}
                </h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('network_posture.table.description') }}
                </p>

                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="px-3 py-2">{{ __('network_posture.table.device') }}</th>
                                <th class="px-3 py-2">{{ __('network_posture.table.firmware') }}</th>
                                <th class="px-3 py-2">{{ __('network_posture.table.captured') }}</th>
                                <th class="px-3 py-2">{{ __('network_posture.table.collectors') }}</th>
                                <th class="px-3 py-2">{{ __('network_posture.table.failing') }}</th>
                                <th class="px-3 py-2">{{ __('network_posture.table.baseline') }}</th>
                                <th class="px-3 py-2">{{ __('network_posture.table.config_changed') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($devices as $device)
                                <tr wire:key="network-device-{{ $device['externalId'] }}">
                                    <td class="px-3 py-3 font-medium text-gray-900 dark:text-white">
                                        @if ($device['assetId'] !== null)
                                            <a
                                                class="text-primary-600 hover:text-primary-500 dark:text-primary-400"
                                                href="{{ \App\Filament\Resources\AssetResource::getUrl('view', ['record' => $device['assetId']]) }}"
                                            >
                                                {{ $device['identifier'] }}
                                            </a>
                                        @else
                                            {{ $device['identifier'] }}
                                        @endif
                                        <p class="mt-1 text-xs font-normal text-gray-500 dark:text-gray-400">
                                            {{ $device['vendor'] ?? __('network_posture.badges.unknown') }}
                                        </p>
                                    </td>
                                    <td class="px-3 py-3 text-gray-700 dark:text-gray-200">
                                        {{ $device['osVersion'] ?? __('network_posture.badges.unknown') }}
                                    </td>
                                    <td class="px-3 py-3">
                                        @if ($device['capturedAt'] === null)
                                            <x-filament::badge color="gray">{{ __('network_posture.badges.unknown') }}</x-filament::badge>
                                        @else
                                            <x-filament::badge :color="$device['fresh'] ? 'success' : 'warning'">
                                                {{ $device['fresh'] ? __('network_posture.badges.fresh') : __('network_posture.badges.stale') }}
                                            </x-filament::badge>
                                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                                {{ $device['capturedAt']->diffForHumans() }}
                                            </p>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3">
                                        @if ($device['collectors'] === [])
                                            <x-filament::badge color="warning">{{ __('network_posture.badges.unknown') }}</x-filament::badge>
                                        @else
                                            @php($readable = count($device['collectors']) - count($device['unreadable']))
                                            <x-filament::badge :color="$device['unreadable'] === [] ? 'success' : 'warning'">
                                                {{ __('network_posture.collectors.readable', ['readable' => $readable, 'total' => count($device['collectors'])]) }}
                                            </x-filament::badge>
                                            @if ($device['unreadable'] !== [])
                                                <div class="mt-1 flex flex-wrap gap-1">
                                                    @foreach ($device['unreadable'] as $name)
                                                        <span class="rounded bg-amber-50 px-1.5 py-0.5 text-xs text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">
                                                            {{ $name }}: {{ $device['collectors'][$name] ?? __('network_posture.badges.unknown') }}
                                                        </span>
                                                    @endforeach
                                                </div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="px-3 py-3">
                                        <x-filament::badge :color="$device['failing'] > 0 ? 'danger' : 'success'">
                                            {{ $device['failing'] }}
                                        </x-filament::badge>
                                    </td>
                                    <td class="px-3 py-3">
                                        @if ($device['drift'] === true)
                                            <x-filament::badge color="danger">{{ __('network_posture.badges.drift') }}</x-filament::badge>
                                        @elseif ($device['drift'] === false)
                                            <x-filament::badge color="success">{{ __('network_posture.badges.approved') }}</x-filament::badge>
                                        @else
                                            <x-filament::badge color="gray">{{ __('network_posture.badges.no_baseline') }}</x-filament::badge>
                                        @endif
                                        @if ($device['baselineApprovedAt'] !== null)
                                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                                {{ $device['baselineApprovedAt']->diffForHumans() }}
                                            </p>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 text-xs text-gray-500 dark:text-gray-400">
                                        {{ $device['configChangedAt']?->diffForHumans() ?? __('network_posture.badges.unknown') }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>

            <x-filament::section>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ __('network_posture.failures.heading') }}
                </h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('network_posture.failures.description') }}
                </p>

                @if ($failures === [])
                    <p class="mt-4 text-sm text-emerald-600 dark:text-emerald-400">
                        {{ __('network_posture.failures.empty') }}
                    </p>
                @else
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="px-3 py-2">{{ __('network_posture.failures.check') }}</th>
                                    <th class="px-3 py-2">{{ __('network_posture.failures.control') }}</th>
                                    <th class="px-3 py-2">{{ __('network_posture.failures.severity') }}</th>
                                    <th class="px-3 py-2">{{ __('network_posture.failures.devices') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($failures as $failure)
                                    <tr wire:key="network-failure-{{ $failure['ruleId'] }}">
                                        <td class="px-3 py-3 text-gray-900 dark:text-white">
                                            {{ $failure['title'] }}
                                            @if ($failure['check'] !== null)
                                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $failure['check'] }}</p>
                                            @endif
                                        </td>
                                        <td class="px-3 py-3 text-gray-700 dark:text-gray-200">
                                            {{ $failure['control'] ?? __('network_posture.badges.unknown') }}
                                        </td>
                                        <td class="px-3 py-3">
                                            <x-filament::badge color="danger">
                                                {{ $failure['severity'] ?? __('network_posture.badges.unknown') }}
                                            </x-filament::badge>
                                        </td>
                                        <td class="px-3 py-3">
                                            <div class="flex flex-wrap gap-1">
                                                @foreach ($failure['devices'] as $name)
                                                    <span class="rounded bg-red-50 px-1.5 py-0.5 text-xs text-red-700 dark:bg-red-500/10 dark:text-red-300">
                                                        {{ $name }}
                                                    </span>
                                                @endforeach
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
