<?php

namespace App\Console\Commands;

use App\Enums\EvidenceSeverity;
use App\Models\Control;
use App\Models\ControlValidationRule;
use App\Models\Standard;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Turn a reviewed rule pack into enabled validation rules.
 *
 * A rule is data: one control, one evidence type, and a list of fact
 * assertions. Importing is idempotent; a changed check disables the old rule
 * and writes a new version instead of editing history. A check whose control
 * has not been imported is skipped and reported, never guessed.
 */
class ImportNetworkPostureRules extends Command
{
    protected $signature = 'opengrc:network:rules:import
                            {pack? : Rule pack key from config/network_posture.php}
                            {--standard= : Override the imported standard code}
                            {--dry-run : Report what would change without writing}
                            {--json : Output machine-readable JSON}';

    protected $description = 'Import a network posture rule pack into control validation rules';

    public function handle(): int
    {
        $packs = config('network_posture.packs', []);
        $packKey = (string) ($this->argument('pack') ?: config('network_posture.default_pack'));

        if (! is_array($packs) || ! is_array($packs[$packKey] ?? null)) {
            $this->error("No network posture rule pack [{$packKey}].");

            return self::FAILURE;
        }

        $pack = $packs[$packKey];
        $standardCode = (string) ($this->option('standard') ?: ($pack['standard'] ?? ''));
        $standard = $standardCode === ''
            ? null
            : Standard::query()->where('code', $standardCode)->first();

        if ($standardCode !== '' && $standard === null) {
            $this->error("Standard [{$standardCode}] is not imported. Import the framework before its rules.");

            return self::FAILURE;
        }

        $checks = $pack['checks'] ?? null;

        if (! is_array($checks) || $checks === []) {
            $this->error("Rule pack [{$packKey}] has no checks.");

            return self::FAILURE;
        }

        $evidenceType = (string) config('network_posture.evidence_type', 'network-posture');
        $dryRun = (bool) $this->option('dry-run');
        $report = [
            'pack' => $packKey,
            'pack_version' => (int) ($pack['version'] ?? 1),
            'standard' => $standardCode !== '' ? $standardCode : null,
            'checks' => count($checks),
            'created' => 0,
            'versioned' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'missing_controls' => [],
            'dry_run' => $dryRun,
        ];

        foreach ($checks as $check) {
            if (! is_array($check)) {
                $report['skipped']++;

                continue;
            }

            $checkId = trim((string) ($check['id'] ?? ''));
            $controlCode = trim((string) ($check['control'] ?? ''));

            if ($checkId === '' || $controlCode === '') {
                throw new InvalidArgumentException('Every check needs an id and a control code.');
            }

            $control = $this->control($controlCode, $standard?->getKey());

            if ($control === null) {
                $report['skipped']++;
                $report['missing_controls'][$controlCode] = true;

                continue;
            }

            $definition = [
                'match' => ['evidence_type' => $evidenceType],
                'assert' => array_values((array) ($check['assert'] ?? [])),
                'check' => $checkId,
                'pack' => $packKey,
                'pack_version' => (int) ($pack['version'] ?? 1),
                'title' => (string) ($check['title'] ?? $checkId),
                'outcome' => $pack['outcome'] ?? null,
                'baseline' => (bool) ($check['baseline'] ?? false),
            ];

            $existing = $this->existingRule($control, $packKey, $checkId);

            if ($existing !== null && $this->sameMeaning($existing, $definition)) {
                // A pack version bump without a changed check is metadata, not
                // a new rule. Keep one rule and refresh the pack version.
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
                'severity' => $this->severity($check['severity'] ?? 'medium'),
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
                    ['Pack', $report['pack'].' v'.$report['pack_version']],
                    ['Standard', $report['standard'] ?? '—'],
                    ['Checks', $report['checks']],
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
                    .'. Import the standard first; those checks were not guessed.'
                );
            }
        }

        if ($report['created'] === 0 && $report['versioned'] === 0 && $report['unchanged'] === 0) {
            $this->error('No rule was imported. Import the standard or correct the pack.');

            return self::FAILURE;
        }

        if (! $this->option('json')) {
            $this->info($dryRun ? 'Dry run: nothing was written.' : 'Network posture rules imported.');
        }

        return self::SUCCESS;
    }

    private function control(string $code, ?int $standardId): ?Control
    {
        return Control::query()
            ->where('code', $code)
            ->when($standardId !== null, fn ($query) => $query->where('standard_id', $standardId))
            ->first();
    }

    private function existingRule(Control $control, string $pack, string $checkId): ?ControlValidationRule
    {
        return ControlValidationRule::query()
            ->where('control_id', $control->getKey())
            ->where('enabled', true)
            ->orderByDesc('version')
            ->get()
            ->first(fn (ControlValidationRule $rule): bool => data_get($rule->definition, 'pack') === $pack
                && data_get($rule->definition, 'check') === $checkId);
    }

    /**
     * Compare the meaning of two definitions. `pack_version` is provenance, not
     * an assertion: bumping a pack must not disable every rule in it.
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
