<?php

namespace App\Models;

use App\Enums\OutcomeMetricStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * A dated projection of one security outcome.
 *
 * Rows are snapshots, not state. The latest row is what the UI reads; older
 * rows are kept so a change in the number can be explained. The evidence that
 * produced the number is referenced, never copied into this table.
 */
class OutcomeMetricSnapshot extends Model
{
    protected $fillable = [
        'metric_key',
        'value',
        'numerator',
        'denominator',
        'unit',
        'status',
        'stale',
        'as_of',
        'freshness_hours',
        'source_keys',
        'evidence_record_ids',
        'breakdown',
        'definition_version',
        'computed_at',
    ];

    protected $casts = [
        'value' => 'float',
        'numerator' => 'integer',
        'denominator' => 'integer',
        'status' => OutcomeMetricStatus::class,
        'stale' => 'boolean',
        'as_of' => 'datetime',
        'freshness_hours' => 'integer',
        'source_keys' => 'array',
        'evidence_record_ids' => 'array',
        'breakdown' => 'array',
        'computed_at' => 'datetime',
    ];

    public static function latestFor(string $key): ?self
    {
        return static::query()
            ->where('metric_key', $key)
            ->orderByDesc('computed_at')
            ->orderByDesc('id')
            ->first();
    }
}
