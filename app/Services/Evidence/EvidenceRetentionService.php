<?php

namespace App\Services\Evidence;

use App\Enums\DeletionJobStatus;
use App\Models\DeletionJob;
use App\Models\EvidenceArtifact;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRetentionPolicy;
use App\Models\LegalHold;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Apply evidence retention policies to stored artifact files (ADR 0072).
 *
 * Immutable evidence records and their metadata are never deleted: retention
 * disposes original artifact bytes once the policy window has elapsed and no
 * active legal hold applies. The immutable record and artifact hash stay for
 * chain-of-custody, and every run records what was checked, deleted or
 * skipped. A legal hold always takes precedence over disposal.
 */
final class EvidenceRetentionService
{
    public function run(
        ?int $policyId = null,
        bool $dryRun = false,
        ?int $requestedById = null,
    ): DeletionJob {
        $policies = $policyId !== null
            ? EvidenceRetentionPolicy::query()->whereKey($policyId)->get()
            : EvidenceRetentionPolicy::query()
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', today()))
                ->orderBy('id')
                ->get();

        $job = DeletionJob::create([
            'policy_id' => $policies->count() === 1 ? $policies->first()?->getKey() : null,
            'status' => DeletionJobStatus::Pending,
            'dry_run' => $dryRun,
            'requested_by_id' => $requestedById,
        ]);

        $job->markRunning();

        $checked = 0;
        $deleted = 0;
        $skipped = 0;
        $details = [];

        $addDetail = function (array $entry) use (&$details): void {
            if (count($details) < 1000) {
                $details[] = $entry;
            }
        };

        try {
            foreach ($policies as $policy) {
                $retentionDays = $policy->retention_days;

                if ($retentionDays === null || $retentionDays <= 0) {
                    continue;
                }

                EvidenceRecord::query()
                    ->where('retention_policy_id', $policy->getKey())
                    ->orderBy('id')
                    ->chunkById(200, function ($records) use (
                        $policy,
                        $retentionDays,
                        $dryRun,
                        &$checked,
                        &$deleted,
                        &$skipped,
                        $addDetail,
                    ): void {
                        foreach ($records as $record) {
                            if (! $record instanceof EvidenceRecord) {
                                continue;
                            }

                            $start = match ($policy->start_event) {
                                'created' => $record->created_at,
                                'ingested' => $record->ingested_at,
                                default => $record->collected_at,
                            };

                            if ($start instanceof Carbon === false) {
                                continue;
                            }

                            if ($start->copy()->addDays($retentionDays)->isFuture()) {
                                continue;
                            }

                            $artifacts = $record->artifacts()->get();

                            if ($artifacts->isEmpty()) {
                                $skipped++;
                                $addDetail([
                                    'evidence_record_id' => $record->getKey(),
                                    'artifact_id' => null,
                                    'action' => 'skipped',
                                    'reason' => 'no_stored_artifact',
                                ]);

                                continue;
                            }

                            foreach ($artifacts as $artifact) {
                                if (! $artifact instanceof EvidenceArtifact) {
                                    continue;
                                }

                                if ($artifact->path === null || $artifact->path === '' || $artifact->isDisposed()) {
                                    $skipped++;
                                    $addDetail([
                                        'evidence_record_id' => $record->getKey(),
                                        'artifact_id' => $artifact->getKey(),
                                        'action' => 'skipped',
                                        'reason' => $artifact->isDisposed() ? 'already_disposed' : 'metadata_only',
                                    ]);

                                    continue;
                                }

                                $checked++;

                                $held = $artifact->legal_hold_status
                                    || LegalHold::query()
                                        ->active()
                                        ->where(function ($query) use ($record, $artifact): void {
                                            $query->where('evidence_record_id', $record->getKey())
                                                ->orWhere('evidence_artifact_id', $artifact->getKey());
                                        })
                                        ->exists();

                                if ($held) {
                                    $skipped++;
                                    $addDetail([
                                        'evidence_record_id' => $record->getKey(),
                                        'artifact_id' => $artifact->getKey(),
                                        'action' => 'skipped',
                                        'reason' => 'legal_hold',
                                    ]);

                                    continue;
                                }

                                if ($dryRun) {
                                    $addDetail([
                                        'evidence_record_id' => $record->getKey(),
                                        'artifact_id' => $artifact->getKey(),
                                        'action' => 'would_dispose',
                                        'reason' => 'retention_expired',
                                    ]);

                                    continue;
                                }

                                $disk = Storage::disk($artifact->disk ?: 'private');

                                if ($disk->exists($artifact->path)) {
                                    $disk->delete($artifact->path);
                                }

                                $artifact->forceFill([
                                    'disposed_at' => now(),
                                    'disposal_method' => $policy->disposal_method,
                                ])->save();

                                $deleted++;
                                $addDetail([
                                    'evidence_record_id' => $record->getKey(),
                                    'artifact_id' => $artifact->getKey(),
                                    'action' => 'disposed',
                                    'reason' => 'retention_expired',
                                ]);
                            }
                        }
                    });
            }

            $job->forceFill([
                'items_checked' => $checked,
                'items_deleted' => $deleted,
                'items_skipped' => $skipped,
                'details' => $details,
            ])->save();

            $job->markCompleted();
        } catch (Throwable $exception) {
            $job->forceFill([
                'items_checked' => $checked,
                'items_deleted' => $deleted,
                'items_skipped' => $skipped,
                'details' => $details,
            ])->save();

            $job->markFailed($exception->getMessage());
        }

        return $job->refresh();
    }
}
