<?php

namespace App\Console\Commands;

use App\Models\EvidenceRetirement;
use App\Models\EvidenceSource;
use App\Models\Finding;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RetireEvidence extends Command
{
    protected $signature = 'opengrc:evidence:retire
                            {source? : Evidence source ID}
                            {external_id? : External identifier to retire}
                            {--reason= : Why this evidence is being retired (minimum 10 characters)}
                            {--restore : Lift the retirement so validation evaluates the evidence again}
                            {--list : List current retirements}';

    protected $description = 'Retire an evidence external identifier from validation without deleting immutable records';

    public function handle(): int
    {
        if ($this->option('list')) {
            $rows = EvidenceRetirement::query()
                ->with('source:id,name')
                ->orderByDesc('id')
                ->get()
                ->map(fn (EvidenceRetirement $retirement): array => [
                    $retirement->source_id,
                    $retirement->source?->name ?? '—',
                    $retirement->external_id,
                    $retirement->retired_at?->toDateTimeString() ?? '—',
                    $retirement->reason,
                ]);

            $this->table(['Source ID', 'Source', 'External ID', 'Retired at', 'Reason'], $rows->all());

            return self::SUCCESS;
        }

        $sourceId = $this->argument('source');
        $externalId = trim((string) $this->argument('external_id'));

        if (! is_numeric($sourceId) || $externalId === '') {
            $this->error('Provide a numeric source ID and an external_id, or use --list.');

            return self::FAILURE;
        }

        $source = EvidenceSource::query()->find((int) $sourceId);

        if ($source === null) {
            $this->error("Evidence source {$sourceId} was not found.");

            return self::FAILURE;
        }

        if ($this->option('restore')) {
            $deleted = EvidenceRetirement::query()
                ->where('source_id', $source->getKey())
                ->where('external_id', $externalId)
                ->delete();

            $this->info($deleted > 0
                ? "Restored {$externalId} for source {$source->name}."
                : "No retirement existed for {$externalId} on source {$source->name}.");

            return self::SUCCESS;
        }

        $reason = trim((string) $this->option('reason'));

        if (mb_strlen($reason) < 10) {
            $this->error('A --reason of at least 10 characters is required.');

            return self::FAILURE;
        }

        $resolved = 0;

        DB::transaction(function () use ($source, $externalId, $reason, &$resolved): void {
            EvidenceRetirement::query()->updateOrCreate(
                ['source_id' => $source->getKey(), 'external_id' => $externalId],
                ['reason' => $reason, 'retired_at' => now(), 'retired_by_id' => null],
            );

            $ruleIds = Finding::query()
                ->where('evidence_source_id', $source->getKey())
                ->whereNotNull('rule_id')
                ->whereNotNull('dedupe_key')
                ->whereIn('status', ['open', 'in_progress'])
                ->distinct()
                ->pluck('rule_id');

            $dedupeKeys = $ruleIds
                ->map(fn ($ruleId): string => hash('sha256', implode('|', [
                    'rule:'.$ruleId,
                    'source:'.$source->getKey(),
                    'asset:'.$externalId,
                ])))
                ->all();

            if ($dedupeKeys === []) {
                return;
            }

            $findings = Finding::query()
                ->where('evidence_source_id', $source->getKey())
                ->whereIn('dedupe_key', $dedupeKeys)
                ->whereIn('status', ['open', 'in_progress'])
                ->get();

            foreach ($findings as $finding) {
                $finding->resolve('Evidence retired: '.Str::limit($reason, 240));
                $resolved++;
            }
        });

        $this->info("Retired {$externalId} for source {$source->name}; resolved {$resolved} finding(s).");

        return self::SUCCESS;
    }
}
