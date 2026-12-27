<?php

namespace App\Console\Commands;

use App\Enums\DeletionJobStatus;
use App\Models\EvidenceRetentionPolicy;
use App\Services\Evidence\EvidenceRetentionService;
use Illuminate\Console\Command;
use Throwable;

class RunEvidenceRetention extends Command
{
    protected $signature = 'opengrc:evidence:retention
                            {--policy= : Apply one retention policy ID}
                            {--apply : Dispose stored artifact files; without this flag the run is a dry run}';

    protected $description = 'Apply evidence retention policies to stored artifact files, respecting legal holds';

    public function handle(EvidenceRetentionService $service): int
    {
        $policyId = $this->option('policy');

        if ($policyId !== null) {
            $policy = EvidenceRetentionPolicy::query()->find($policyId);

            if (! $policy instanceof EvidenceRetentionPolicy) {
                $this->error('No retention policy found for that ID.');

                return self::FAILURE;
            }
        }

        $dryRun = ! (bool) $this->option('apply');
        $job = $service->run(
            $policyId !== null ? (int) $policyId : null,
            $dryRun,
            $this->actorId(),
        );

        $this->table(
            ['Result', 'Value'],
            [
                ['Deletion job', $job->getKey()],
                ['Mode', $job->dry_run ? 'Dry run' : 'Applied'],
                ['Candidates checked', $job->items_checked],
                ['Artifact files disposed', $job->items_deleted],
                ['Items skipped', $job->items_skipped],
                ['Status', $job->status->getLabel()],
            ]
        );

        if ($job->error !== null) {
            $this->error($job->error);
        }

        return $job->status === DeletionJobStatus::Failed
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function actorId(): ?int
    {
        try {
            $id = auth()->id();
        } catch (Throwable) {
            return null;
        }

        return is_numeric($id) ? (int) $id : null;
    }
}
