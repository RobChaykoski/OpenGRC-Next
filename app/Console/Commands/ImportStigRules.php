<?php

namespace App\Console\Commands;

use App\Enums\EvidenceSeverity;
use App\Models\Control;
use App\Models\ControlValidationRule;
use App\Models\Standard;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Turn the reviewed STIG CCI map into benchmark-scoped validation rules.
 *
 * One rule per mapped control. The rule asserts that no check mapped to the
 * control failed and none is unknown, for this benchmark only. Importing is
 * idempotent; a changed definition disables the old rule and writes a new
 * version instead of editing history. A control that has not been imported is
 * skipped and reported, never guessed.
 */
class ImportStigRules extends Command
{
    protected $signature = 'opengrc:stig:rules:import
                            {benchmark? : Benchmark key from config/stig.php}
                            {--standard= : Override the imported standard code}
                            {--dry-run : Report what would change without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Import benchmark-scoped STIG control rules';

    public function handle(): int
    {
        $benchmarks = config('stig.benchmarks', []);
        $benchmarkKey = (string) ($this->argument('benchmark') ?: config('stig.default_benchmark'));

        if (! is_array($benchmarks) || ! is_array($benchmarks[$benchmarkKey] ?? null)) {
            $this->error("No STIG benchmark [{$benchmarkKey}] in config/stig.php.");

            return self::FAILURE;
        }

        $benchmark = $benchmarks[$benchmarkKey];
        $title = trim((string) ($benchmark['title'] ?? ''));
        $slug = trim((string) ($benchmark['slug'] ?? '')) ?: Str::slug($title);

        if ($title === '' || $slug === '') {
            $this->error("Benchmark [{$benchmarkKey}] needs a title and a slug.");

            return self::FAILURE;
        }

        $standardCode = (string) ($this->option('standard') ?: config('stig.standard', 'NIST-800-53r5'));
        $standard = Standard::query()->where('code', $standardCode)->first();

        if ($standard === null) {
            $this->error("Standard [{$standardCode}] is not imported. Import the framework before its rules.");

            return self::FAILURE;
        }

        $codes = $this->controlCodes();

        if ($codes === []) {
            $this->error('The CCI map in config/stig.php names no controls.');

            return self::FAILURE;
        }

        $severity = $this->severity(config('stig.rule_severity', 'medium'));
        $pack = 'stig-'.$benchmarkKey;
        $dryRun = (bool) $this->option('dry-run');

        $report = [
            'benchmark' => $title,
            'benchmark_key' => $benchmarkKey,
            'benchmark_slug' => $slug,
            'standard' => $standardCode,
            'controls' => count($codes),
            'created' => 0,
            'versioned' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'missing_controls' => [],
            'dry_run' => $dryRun,
        ];

        foreach ($codes as $code) {
            $control = Control::query()
                ->where('code', $code)
                ->where('standard_id', $standard->getKey())
                ->first();

            if ($control === null) {
                $report['skipped']++;
                $report['missing_controls'][$code] = true;

                continue;
            }

            $definition = [
                'match' => [
                    'evidence_type' => (string) config('stig.evidence_type', 'stig-checklist'),
                    'benchmark_slug' => [$slug],
                ],
                'assert' => [
                    ['path' => 'controls.'.$code.'.failed', 'op' => 'eq', 'value' => 0],
                    ['path' => 'controls.'.$code.'.unknown', 'op' => 'eq', 'value' => 0],
                ],
                'check' => 'STIG-'.$code,
                'pack' => $pack,
                'pack_version' => 1,
                'title' => $title.' checks mapped to '.$code,
                'outcome' => null,
            ];

            $existing = $this->existingRule($control, $pack, 'STIG-'.$code);

            if ($existing !== null && $this->sameMeaning($existing, $definition)) {
                if (! $dryRun && $existing->definition != $definition) {
                    $existing->forceFill(['definition' => $definition])->save();
                }

                $report['unchanged']++;

                continue;
            }

            if ($dryRun) {
                $existing === null ? $report['created']++ : $report['versioned']++;

                continue;
            }

            if ($existing !== null) {
                $existing->forceFill(['enabled' => false])->save();
                $report['versioned']++;
            } else {
                $report['created']++;
            }

            ControlValidationRule::query()->create([
                'control_id' => $control->getKey(),
                'source_id' => null,
                'definition' => $definition,
                'severity' => $severity,
                'enabled' => true,
                'version' => $this->nextVersion($control),
            ]);
        }

        $report['missing_controls'] = array_keys($report['missing_controls']);

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_merge(['generated_at' => now()->toIso8601String()], $report),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));
        } else {
            $this->table(
                ['Field', 'Value'],
                [
                    ['Benchmark', $report['benchmark']],
                    ['Standard', $report['standard']],
                    ['Controls', $report['controls']],
                    ['Created', $report['created']],
                    ['Versioned', $report['versioned']],
                    ['Unchanged', $report['unchanged']],
                    ['Skipped', $report['skipped']],
                    ['Dry run', $report['dry_run'] ? 'yes' : 'no'],
                ]
            );

            if ($report['missing_controls'] !== []) {
                $this->warn(
                    'No imported control for: '.implode(', ', $report['missing_controls'])
                    .'. Import the standard first; those rules were not guessed.'
                );
            }
        }

        if ($report['created'] === 0 && $report['versioned'] === 0 && $report['unchanged'] === 0) {
            $this->error('No rule was imported. Import the standard or correct the CCI map.');

            return self::FAILURE;
        }

        if (! $this->option('json')) {
            $this->info($dryRun ? 'Dry run: nothing was written.' : 'STIG rules imported.');
        }

        return self::SUCCESS;
    }

    /**
     * Every distinct control named by the CCI map, in a stable order.
     *
     * @return list<string>
     */
    private function controlCodes(): array
    {
        $codes = [];

        foreach ((array) config('stig.cci_controls', []) as $mapped) {
            foreach ((array) $mapped as $code) {
                $code = trim((string) $code);

                if ($code !== '') {
                    $codes[$code] = true;
                }
            }
        }

        $codes = array_keys($codes);
        sort($codes);

        return $codes;
    }

    private function existingRule(Control $control, string $pack, string $check): ?ControlValidationRule
    {
        return ControlValidationRule::query()
            ->where('control_id', $control->getKey())
            ->where('enabled', true)
            ->orderByDesc('version')
            ->get()
            ->first(fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'pack') === $pack
                && data_get($rule->definition, 'check') === $check);
    }

    /**
     * `pack_version` is provenance, not an assertion: bumping a pack must not
     * disable every rule in it.
     *
     * @param  array<string, mixed>  $definition
     */
    private function sameMeaning(ControlValidationRule $rule, array $definition): bool
    {
        $existing = is_array($rule->definition) ? $rule->definition : [];
        $compare = $definition;

        unset($existing['pack_version'], $compare['pack_version']);

        return $existing == $compare;
    }

    private function nextVersion(Control $control): int
    {
        return ((int) ControlValidationRule::query()
            ->where('control_id', $control->getKey())
            ->max('version')) + 1;
    }

    private function severity(mixed $value): EvidenceSeverity
    {
        $severity = EvidenceSeverity::tryFrom(strtolower(trim((string) $value)));

        if ($severity === null) {
            throw new InvalidArgumentException(
                'Unknown severity ['.$value.']. Use low, medium, high or critical.'
            );
        }

        return $severity;
    }
}
