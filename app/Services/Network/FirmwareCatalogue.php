<?php

namespace App\Services\Network;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Resolve the firmware lifecycle entry for a device.
 *
 * The catalogue is configuration, not a live vendor feed. An unknown vendor or
 * series returns null, and the ingest leaves the firmware facts absent so the
 * rule is Unknown. A stale catalogue produces a visible failure, not a silent
 * pass.
 */
final class FirmwareCatalogue
{
    public function version(): int
    {
        return (int) config('network_firmware.version', 1);
    }

    public function updatedAt(): ?string
    {
        return $this->string(config('network_firmware.updated_at'));
    }

    /**
     * @return array{
     *     vendor: string,
     *     series: string,
     *     latest: string|null,
     *     supported: bool|null,
     *     eol: string|null,
     *     checkedAt: string|null,
     *     source: string|null
     * }|null
     */
    public function entry(string $vendor, string $version, ?string $series = null): ?array
    {
        $vendor = strtolower(trim($vendor));
        $series = $this->series($version, $series);

        if ($vendor === '' || $series === null) {
            return null;
        }

        // Series keys contain dots (`24.7`), so they cannot be read with dot
        // notation; read the vendor map and index it directly.
        $vendors = config('network_firmware.vendors', []);
        $vendorConfig = is_array($vendors) && is_array($vendors[$vendor] ?? null) ? $vendors[$vendor] : null;
        $seriesConfig = is_array($vendorConfig['series'] ?? null) ? $vendorConfig['series'] : null;
        $entry = is_array($seriesConfig[$series] ?? null) ? $seriesConfig[$series] : null;

        if ($entry === null) {
            return null;
        }

        return [
            'vendor' => $vendor,
            'series' => $series,
            'latest' => $this->string($entry['latest'] ?? null),
            'supported' => array_key_exists('supported', $entry) ? (bool) $entry['supported'] : null,
            'eol' => $this->string($entry['eol'] ?? null),
            'checkedAt' => $this->string($entry['checked_at'] ?? null),
            'source' => $this->string($entry['source'] ?? null)
                ?? $this->string($vendorConfig['source'] ?? null),
        ];
    }

    /**
     * The firmware facts the catalogue can fill in. A fact the collector already
     * supplied is left to the caller and wins.
     *
     * @return array<string, mixed>
     */
    public function facts(string $vendor, string $version, ?string $series = null): array
    {
        $entry = $this->entry($vendor, $version, $series);

        if ($entry === null) {
            return [];
        }

        $facts = [];

        if ($entry['latest'] !== null) {
            $facts['latestVersion'] = $entry['latest'];
            $facts['current'] = version_compare($version, $entry['latest'], '==');
        }

        $eolPassed = null;

        if ($entry['eol'] !== null) {
            $eol = $this->date($entry['eol']);
            $eolPassed = $eol?->isPast();
            $facts['eolDate'] = $entry['eol'];
        }

        if ($entry['supported'] !== null || $eolPassed !== null) {
            $facts['endOfSupport'] = $entry['supported'] === false || $eolPassed === true;
        }

        $facts['catalogue'] = array_filter([
            'version' => $this->version(),
            'updatedAt' => $this->updatedAt(),
            'checkedAt' => $entry['checkedAt'],
            'source' => $entry['source'],
        ], fn (mixed $value): bool => $value !== null);

        return $facts;
    }

    public function series(string $version, ?string $explicit = null): ?string
    {
        if ($explicit !== null && trim($explicit) !== '') {
            return trim($explicit);
        }

        $parts = preg_split('/[._-]/', trim($version));

        if (! is_array($parts) || count($parts) < 2) {
            return null;
        }

        return $parts[0].'.'.$parts[1];
    }

    private function date(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
