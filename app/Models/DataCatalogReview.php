<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A reviewer decision on a catalog-discovered database suggestion.
 *
 * The decision records who reviewed the suggestion and which data asset (if
 * any) was created or linked. It never stores database credentials or rows.
 */
class DataCatalogReview extends Model
{
    use LogsActivity;

    public const SOURCE_OPENMETADATA = 'openmetadata';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DISMISSED = 'dismissed';

    protected $fillable = [
        'source',
        'external_key',
        'service_name',
        'database_name',
        'status',
        'data_asset_id',
        'reviewer_id',
        'suggestion',
        'reviewed_at',
    ];

    protected $casts = [
        'suggestion' => 'array',
        'reviewed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<DataAsset, $this>
     */
    public function dataAsset(): BelongsTo
    {
        return $this->belongsTo(DataAsset::class, 'data_asset_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'source',
                'external_key',
                'service_name',
                'database_name',
                'status',
                'data_asset_id',
                'reviewer_id',
                'reviewed_at',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
