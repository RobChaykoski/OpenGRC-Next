<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A metric key attached to a practice.
 *
 * The metric itself is a projection in config/outcome_metrics.php. This row is
 * the link between the business practice and the measurement.
 */
class PracticeMetric extends Model
{
    protected $fillable = ['practice_id', 'metric_key'];

    public function practice(): BelongsTo
    {
        return $this->belongsTo(Practice::class);
    }
}
