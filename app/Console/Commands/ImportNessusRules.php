<?php

namespace App\Console\Commands;

use App\Enums\EvidenceSeverity;
use App\Models\Control;
use App\Models\ControlValidationRule;
use App\Models\Standard;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Create the patch-threshold rule for each mapped control.
 *
 * The rule asserts that a host has no critical or high findings. It is
 * idempotent; a changed definition disables the old rule and writes a new
 * version. A control that has not been imported is skipped and reported.
 */
class ImportNessusRules extends Command
{
    protected $signature = 'opengrc:nessus:rules:import
                            {--standard= : Override the imported standard code}
                            {--dry-run : Report what would change without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Import the Nessus patch-threshold rule for mapped controls';

    public function handle(): int
    {
        $standardCode = (string) ($this->option('standard') ?: config('patch.standard', 'NIST-800-53r5'));
        $standard = Standard::query()->where('code', $standardCode)->first();

        if ($standard === null) {
            $this->error("Standard [{$standardCode}] is not imported. Import the framework before its rules.");

            return self::FAILURE;
        }

        $controls = array_values(array_filter(
            array_map(
                static fn (mixed $code): string => trim((string) $code),
                (array) config('patch.controls', []),
            ),
            static fn (string $code): bool => $code !== '',
        ));

        if ($controls === []) {
            $this->error('config/patch.php names no controls.');

            return self::FAILURE;
        }

        $severity = $this->severity(config('patch.rule_severity', 'high'));
        $dryRun = (bool) $this->option('dry-run');
        $report = [
            'standard' => $standardCode,
            'controls' => count($controls),
            'created' => 0,
            'versioned' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'missing_controls' => [],
            'dry_run' => $dryRun,
        ];

        foreach ($controls as $code) {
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
                'match' => ['evidence_type' => (string) config('patch.evidence_type', 'nessus-patch')],
                'assert' => [
                    ['path' => 'counts.critical', 'op' => 'eq', 'value' => 0],
                    ['path' => 'counts.high', 'op' => 'eq', 'value' => 0],
                ],
                'check' => 'NESSUS-PATCH-'.$code,
                'pack' => 'nessus-patch',
                'pack_version' => 1,
                'title' => 'Nessus patch scan: no critical or high findings',
                'outcome' => null,
            ];

            $check = 'NESSUS-PATCH-'.$code;
            $existing = $this->existingRule($control, 'nessus-patch', $check);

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
            $this->error('No rule was imported. Import the standard or correct config/patch.php.');

            return self::FAILURE;
        }

        if (! $this->option('json')) {
            $this->info($dryRun ? 'Dry run: nothing was written.' : 'Nessus rules imported.');
        }

        return self::SUCCESS;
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
