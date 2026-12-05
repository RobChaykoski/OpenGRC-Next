<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The approved configuration hash for one network device.
 *
 * The device identity is the connector external id (`network:<hostname>`), not
 * the asset id, so a later register link does not lose the approval. The hash is
 * a SHA-256 digest; the configuration itself stays in the collector.
 */
class NetworkConfigBaseline extends Model
{
    protected $fillable = [
        'external_id',
        'asset_id',
        'config_hash',
        'approved_by',
        'approved_at',
        'note',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
