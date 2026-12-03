<x-filament-panels::page>
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                {{ $outcome->code }}
                @if ($outcome->category)
                    &middot; {{ $outcome->category }}
                @endif
            </div>
            <h2 class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">
                {{ $outcome->name }}
            </h2>
            @if ($outcome->evidence_expectation)
                <p class="mt-2 max-w-3xl text-sm text-gray-500 dark:text-gray-400">
                    {{ $outcome->evidence_expectation }}
                </p>
            @endif
        </div>

        <x-filament::badge :color="$this->statusColor()">
            {{ __('assurance.status.'.$outcomeStatus) }}
        </x-filament::badge>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('assurance.outcome.coverage') }}</div>
            <div class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ $coveragePercent }}%</div>
            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ __('assurance.outcome.controls_covered', ['covered' => $coveredControls, 'total' => $totalControls]) }}
            </div>
        </div>

        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('assurance.outcome.owner') }}</div>
            <div class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">
                {{ $ownerNames === [] ? __('assurance.outcome.unassigned') : implode(', ', $ownerNames) }}
            </div>
        </div>

        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('assurance.outcome.evidence') }}</div>
            <div class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ count($evidenceRows) }}</div>
        </div>

        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('assurance.outcome.risks') }}</div>
            <div class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ $riskCount }}</div>
        </div>

        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="text-sm text-gray-500 dark:text-gray-400">{{ __('assurance.outcome.assets') }}</div>
            <div class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ $assetCount }}</div>
        </div>
    </div>

    @if ($frameworkCodes !== [])
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('assurance.outcome.frameworks_heading') }}:</span>
            @foreach ($frameworkCodes as $frameworkCode)
                <x-filament::badge color="gray">{{ $frameworkCode }}</x-filament::badge>
            @endforeach
        </div>
    @endif

    <details class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">
            {{ __('assurance.outcome.frameworks_heading') }}
        </summary>

        <div class="border-t border-gray-200 dark:border-white/10">
            @if ($controlRows === [])
                <div class="px-4 py-6 text-sm text-gray-500 dark:text-gray-400">
                    <p>{{ __('assurance.outcome.no_controls') }}</p>
                    <p class="mt-1">{{ __('assurance.outcome.no_controls_help') }}</p>
                </div>
            @else
                <table class="w-full text-sm">
                    <thead class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2">{{ __('assurance.outcome.framework') }}</th>
                            <th class="px-4 py-2">{{ __('assurance.outcome.requirement') }}</th>
                            <th class="px-4 py-2">{{ __('assurance.outcome.status') }}</th>
                            <th class="px-4 py-2">{{ __('assurance.outcome.evidence_count') }}</th>
                            <th class="px-4 py-2">{{ __('assurance.outcome.latest') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($controlRows as $row)
                            @php($color = match ($row['status']) {
                                'covered' => 'success',
                                'validation_failing' => 'danger',
                                default => 'warning',
                            })
                            <tr>
                                <td class="px-4 py-2">
                                    <div class="font-medium text-gray-950 dark:text-white">{{ $row['standard_name'] ?: $row['standard_code'] }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $row['standard_code'] }}</div>
                                </td>
                                <td class="px-4 py-2">
                                    <a href="{{ $this->controlUrl($row['id']) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                        {{ $row['code'] }}
                                    </a>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $row['title'] }}</div>
                                </td>
                                <td class="px-4 py-2">
                                    <x-filament::badge :color="$color">{{ __('assurance.status.'.$row['status']) }}</x-filament::badge>
                                </td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $row['evidence_count'] }}</td>
                                <td class="px-4 py-2 text-gray-500 dark:text-gray-400">{{ $row['latest_evidence_at'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </details>

    <details class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">
            {{ __('assurance.outcome.evidence_heading') }}
        </summary>

        <div class="border-t border-gray-200 dark:border-white/10">
            @if ($evidenceRows === [])
                <div class="px-4 py-6 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('assurance.outcome.no_evidence') }}
                </div>
            @else
                <table class="w-full text-sm">
                    <thead class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2">Requirement</th>
                            <th class="px-4 py-2">Evidence</th>
                            <th class="px-4 py-2">Source</th>
                            <th class="px-4 py-2">Status</th>
                            <th class="px-4 py-2">Collected</th>
                            <th class="px-4 py-2">Hash</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($evidenceRows as $row)
                            <tr>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $row['control_code'] }}</td>
                                <td class="px-4 py-2">
                                    <div class="font-medium text-gray-950 dark:text-white">{{ $row['evidence_type'] }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $row['external_id'] }}</div>
                                </td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $row['source'] ?: '—' }}</td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $row['status'] }}</td>
                                <td class="px-4 py-2 text-gray-500 dark:text-gray-400">{{ $row['collected_at'] }}</td>
                                <td class="px-4 py-2 font-mono text-xs text-gray-500 dark:text-gray-400">{{ $row['hash'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </details>

    <details class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">
            {{ __('assurance.outcome.findings_heading') }}
        </summary>

        <div class="border-t border-gray-200 dark:border-white/10">
            @if ($findingRows === [])
                <div class="px-4 py-6 text-sm text-gray-500 dark:text-gray-400">
                    {{ __('assurance.outcome.no_findings') }}
                </div>
            @else
                <table class="w-full text-sm">
                    <thead class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2">Finding</th>
                            <th class="px-4 py-2">Severity</th>
                            <th class="px-4 py-2">Owner</th>
                            <th class="px-4 py-2">Due</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($findingRows as $row)
                            <tr>
                                <td class="px-4 py-2 text-gray-950 dark:text-white">{{ $row['title'] }}</td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $row['severity'] }}</td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $row['owner'] ?: '—' }}</td>
                                <td class="px-4 py-2 text-gray-500 dark:text-gray-400">{{ $row['due_at'] ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </details>

    <div class="flex flex-wrap gap-3">
        <x-filament::button tag="a" :href="$this->matrixUrl()" color="gray" icon="heroicon-o-arrow-left">
            {{ __('assurance.outcome.back') }}
        </x-filament::button>

        @if ($controlRows !== [])
            <x-filament::button tag="a" :href="$this->controlUrl($controlRows[0]['id'])" icon="heroicon-o-document-text">
                {{ __('assurance.outcome.open_control') }}
            </x-filament::button>
        @endif

        <x-filament::button tag="a" :href="$this->findingsUrl()" color="warning" icon="heroicon-o-exclamation-triangle">
            {{ __('assurance.outcome.open_findings') }}
        </x-filament::button>
    </div>
</x-filament-panels::page>
