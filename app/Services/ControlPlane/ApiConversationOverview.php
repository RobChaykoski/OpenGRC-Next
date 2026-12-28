<?php

namespace App\Services\ControlPlane;

use App\Models\ApiConversationEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Read-only summary of metadata-only API conversations from the last day.
 *
 * The page never renders secrets, headers, bodies, query strings or raw
 * identifiers; the recorder guarantees the stored rows are already sanitised.
 */
final class ApiConversationOverview
{
    /**
     * @return array{
     *     total: int,
     *     successful: int,
     *     failed: int,
     *     success_rate: float|null,
     *     avg_latency: int|null,
     *     last_seen: CarbonInterface|null,
     *     connections: array<int, array<string, mixed>>,
     *     recent: array<int, array<string, mixed>>,
     *     directions: array<int, string>,
     *     targets: array<int, string>,
     *     filters: array{direction: string|null, target: string|null},
     *     window_hours: int
     * }
     */
    public function overview(?string $direction = null, ?string $target = null): array
    {
        $direction = in_array($direction, ['inbound', 'outbound'], true) ? $direction : null;
        $target = is_string($target) && trim($target) !== '' ? mb_substr(trim($target), 0, 64) : null;

        $events = ApiConversationEvent::query()
            ->since(now()->subDay())
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(2000)
            ->get();

        $total = $events->count();
        $failed = $events->where('success', false)->count();
        $successful = $total - $failed;
        $latencies = $events->pluck('latency_ms')->filter(fn (mixed $value): bool => is_numeric($value))->map(fn (mixed $value): int => (int) $value);
        $lastSeen = $events->first()?->occurred_at;

        $connections = $events
            ->groupBy(fn (ApiConversationEvent $event): string => implode('|', [
                $event->direction,
                $event->source_app,
                (string) ($event->target_app ?? 'unknown'),
            ]))
            ->map(function (Collection $group): array {
                /** @var ApiConversationEvent $first */
                $first = $group->first();
                $calls = $group->count();
                $failures = $group->where('success', false)->count();
                $successRate = $calls > 0 ? round(($calls - $failures) / $calls * 100, 1) : null;
                $latency = $group->pluck('latency_ms')->filter(fn (mixed $value): bool => is_numeric($value));
                $avgLatency = $latency->isNotEmpty() ? (int) round((float) $latency->avg()) : null;

                return [
                    'direction' => $first->direction,
                    'source_app' => $first->source_app,
                    'target_app' => $first->target_app,
                    'calls' => $calls,
                    'failures' => $failures,
                    'success_rate' => $successRate,
                    'avg_latency' => $avgLatency,
                    'last_seen' => $group->max('occurred_at'),
                    'status' => match (true) {
                        $failures === 0 => 'healthy',
                        $successRate !== null && $successRate >= 95 => 'warning',
                        default => 'failing',
                    },
                ];
            })
            ->sortByDesc('calls')
            ->values()
            ->all();

        $targets = $events
            ->flatMap(fn (ApiConversationEvent $event): array => array_filter([
                $event->source_app,
                $event->target_app,
            ]))
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $recent = $events
            ->when($direction !== null, fn (Collection $collection): Collection => $collection->where('direction', $direction))
            ->when($target !== null, fn (Collection $collection): Collection => $collection->filter(
                fn (ApiConversationEvent $event): bool => $event->source_app === $target || $event->target_app === $target
            ))
            ->take(60)
            ->map(fn (ApiConversationEvent $event): array => [
                'occurred_at' => $event->occurred_at,
                'direction' => $event->direction,
                'source_app' => $event->source_app,
                'target_app' => $event->target_app,
                'method' => $event->method,
                'path' => $event->path,
                'status_code' => $event->status_code,
                'latency_ms' => $event->latency_ms,
                'success' => $event->success,
                'error_class' => $event->error_class,
                'error_message' => $event->error_message,
            ])
            ->values()
            ->all();

        return [
            'total' => $total,
            'successful' => $successful,
            'failed' => $failed,
            'success_rate' => $total > 0 ? round($successful / $total * 100, 1) : null,
            'avg_latency' => $latencies->isNotEmpty() ? (int) round((float) $latencies->avg()) : null,
            'last_seen' => $lastSeen,
            'connections' => $connections,
            'recent' => $recent,
            'directions' => $events->pluck('direction')->unique()->sort()->values()->all(),
            'targets' => $targets,
            'filters' => ['direction' => $direction, 'target' => $target],
            'window_hours' => 24,
        ];
    }
}
