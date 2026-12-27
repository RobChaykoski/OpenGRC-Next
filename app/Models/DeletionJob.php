<?php

namespace App\Models;

use App\Enums\DeletionJobStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One retention disposal execution (ADR 0072).
 *
 * The job records candidates, deleted artifact files, skipped items and why.
 * Immutable evidence records are never deleted; only stored artifact bytes
 * whose retention window has expired are disposed.
 */
class DeletionJob extends Model
{
    use LogsActivity;

    protected $fillable = [
        'policy_id',
        'status',
        'dry_run',
        'requested_by_id',
        'scheduled_for',
        'started_at',
        'completed_at',
        'items_checked',
        'items_deleted',
        'items_skipped',
        'error',
        'details',
    ];

    protected $casts = [
        'status' => DeletionJobStatus::class,
        'dry_run' => 'boolean',
        'scheduled_for' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'items_checked' => 'integer',
        'items_deleted' => 'integer',
        'items_skipped' => 'integer',
        'details' => 'array',
    ];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(EvidenceRetentionPolicy::class, 'policy_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function markRunning(): void
    {
        $this->forceFill([
            'status' => DeletionJobStatus::Running,
            'started_at' => $this->started_at ?? now(),
        ])->save();
    }

    public function markCompleted(): void
    {
        $this->forceFill([
            'status' => DeletionJobStatus::Completed,
            'completed_at' => now(),
        ])->save();
    }

    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => DeletionJobStatus::Failed,
            'completed_at' => now(),
            'error' => mb_substr($error, 0, 2000),
        ])->save();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['policy_id', 'status', 'dry_run', 'items_deleted', 'items_skipped'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
