<?php

namespace App\Services\Stig;

/**
 * CCI to NIST SP 800-53 base control lookup.
 *
 * The shipped map is generated from DISA's CCI list by
 * `scripts/cci-to-csv.php`: only a CCI whose Rev. 5 references name exactly one
 * base control is included. Installation additions and reviewed corrections
 * live in `config/stig.php` under `cci_controls` and are merged on top.
 *
 * A CCI that is not in either source returns an empty list. The ingest counts
 * it as unlinked; it is never guessed from a title or a nearby control.
 */
final class CciMap
{
    /** @var array<string, list<string>>|null */
    private ?array $map = null;

    /**
     * @return list<string>
     */
    public function controls(string $cci): array
    {
        $cci = strtoupper(trim($cci));

        if ($cci === '') {
            return [];
        }

        $codes = $this->file()[$cci] ?? [];
        $overrides = config('stig.cci_controls.'.$cci, []);

        if (is_array($overrides)) {
            $codes = array_merge($codes, $overrides);
        }

        $codes = array_map(
            static fn (mixed $code): string => trim((string) $code),
            $codes,
        );

        return array_values(array_unique(array_filter(
            $codes,
            static fn (string $code): bool => $code !== '',
        )));
    }

    /**
     * @return array<string, list<string>>
     */
    private function file(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        $this->map = [];
        $path = config('stig.cci_file');

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return $this->map;
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return $this->map;
        }

        // Header: cci,control,reference
        fgetcsv($handle);

        while (($row = fgetcsv($handle)) !== false) {
            if (! is_array($row) || count($row) < 2) {
                continue;
            }

            $key = strtoupper(trim((string) $row[0]));
            $code = trim((string) $row[1]);

            if ($key === '' || $code === '') {
                continue;
            }

            $this->map[$key][] = $code;
        }

        fclose($handle);

        return $this->map;
    }
}
